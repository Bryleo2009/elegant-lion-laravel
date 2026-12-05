<?php
namespace App\Services;

use App\Models\Barber;
use App\Models\Client;
use App\Models\Service;

class ClientProfileQuestions
{
    public function generate(Client $client): ?array
    {
        $last = $client->appointments()->with(['barber', 'service'])
            ->where('status', 'completed')->where('starts_at', '<=', now())
            ->orderByDesc('starts_at')->orderByDesc('id')->first();
        if (! $last) return null;

        $date = $last->starts_at;
        $questions = [];
        $add = function (string $question, string $answer, array $alternatives) use (&$questions) {
            $alternatives = array_values(array_unique(array_filter(array_map('trim', $alternatives),
                fn ($value) => $value !== '' && mb_strtolower($value) !== mb_strtolower(trim($answer)))));
            if (count($alternatives) < 3 || trim($answer) === '') return;
            shuffle($alternatives);
            $questions[] = [$question, $answer, array_slice($alternatives, 0, 3)];
        };

        // Distractores sintéticos: no consultar nombres de otros clientes.
        $name = trim($client->name);
        if (count(preg_split('/\s+/', $name)) >= 2) {
            // Mantener el número aproximado de palabras para no señalar la respuesta.
            $given = ['Alex', 'Daniel', 'Andrea', 'Gabriel', 'Valeria', 'Martín', 'Camila', 'Javier', 'Lucía', 'Adrián', 'Patricia', 'Renato'];
            $surnames = ['Mendoza', 'Salazar', 'Rojas', 'Vargas', 'Torres', 'Navarro', 'Paredes', 'Medina', 'Castillo', 'Silva', 'Ramos', 'Flores'];
            $words = min(5, count(preg_split('/\s+/', $name)));
            $decoys = [];
            for ($i = 0; $i < 24; $i++) {
                $parts = [$given[random_int(0, count($given)-1)]];
                for ($j = 1; $j < $words; $j++) $parts[] = $surnames[random_int(0, count($surnames)-1)];
                $decoys[] = implode(' ', $parts);
            }
            $add('¿Con qué nombre te registraste?', $name, $decoys);
        }

        $month = fn ($d) => ucfirst($d->copy()->locale('es')->translatedFormat('F \d\e Y'));
        $months = [];
        $monthAnchor = $date->copy()->startOfMonth();
        for ($i = 1; $i <= 11; $i++) $months[] = $month($monthAnchor->copy()->subMonths($i));
        // La fecha real no debe ser siempre la más reciente de las alternativas.
        for ($i = 1; $i <= 11; $i++) {
            $candidate = $monthAnchor->copy()->addMonths($i);
            if ($candidate->lte(now()->startOfMonth())) $months[] = $month($candidate);
        }
        // Si todas las opciones posteriores serían futuras, incluir meses anteriores igualmente.
        $add('¿En qué mes fue tu última cita atendida?', $month($date), $months);
        $add('¿Quién fue tu último barbero?', $last->barber->name,
            Barber::query()->pluck('name')->all());
        $add('¿Cuál fue el último servicio que recibiste?', $last->service->name,
            Service::query()->pluck('name')->all());
        $hours = [];
        for ($hour = 8; $hour <= 21; $hour++) $hours[] = sprintf('%02d:00', $hour);
        $add('¿En qué horario fue tu última cita atendida?', $date->format('H:i'), $hours);
        $add('¿Qué día de la semana fue tu última visita?', ucfirst($date->copy()->locale('es')->translatedFormat('l')),
            ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo']);
        if (! $questions) return null;

        [$question, $correct, $labels] = $questions[random_int(0, count($questions)-1)];
        $labels[] = $correct;
        shuffle($labels);
        $options = [];
        $answer = null;
        foreach ($labels as $label) {
            $id = bin2hex(random_bytes(16));
            $options[] = ['id' => $id, 'label' => $label];
            if ($label === $correct) $answer = $id;
        }
        return ['question' => $question, 'options' => $options, 'answer' => $answer];
    }
}
