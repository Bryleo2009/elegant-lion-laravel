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
        $attended = $last !== null;
        // Si todavía no hay visitas atendidas, usar la última reserva registrada.
        $last ??= $client->appointments()->with(['barber', 'service'])
            ->orderByDesc('created_at')->orderByDesc('id')->first();

        $questions = [];
        $add = function (string $question, string $answer, array $alternatives) use (&$questions) {
            $answer = trim($answer);
            $unique = [];
            foreach ($alternatives as $alternative) {
                $value = trim($alternative);
                $key = mb_strtolower($value);
                if ($value !== '' && $key !== mb_strtolower($answer)) $unique[$key] = $value;
            }
            $alternatives = array_values($unique);
            if (count($alternatives) < 3 || $answer === '') return;
            shuffle($alternatives);
            $questions[] = [$question, $answer, array_slice($alternatives, 0, 3)];
        };

        // Siempre ofrecer la pregunta de nombre, incluso sin citas y con nombres de una palabra.
        // Los distractores son sintéticos; jamás se consultan otros clientes.
        $name = trim($client->name);
        $tokens = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        $given = ['Alex', 'Daniel', 'Andrea', 'Gabriel', 'Valeria', 'Martín', 'Camila', 'Javier', 'Lucía', 'Adrián', 'Patricia', 'Renato'];
        $surnames = ['Mendoza', 'Salazar', 'Rojas', 'Vargas', 'Torres', 'Navarro', 'Paredes', 'Medina', 'Castillo', 'Silva', 'Ramos', 'Flores'];
        $decoys = [];
        for ($i = 0; $i < 40; $i++) {
            $parts = [];
            foreach ($tokens as $j => $token) {
                if (ctype_digit($token)) {
                    $parts[] = (string) random_int(1, 9);
                } else {
                    $pool = $j === 0 ? $given : $surnames;
                    $parts[] = $pool[random_int(0, count($pool)-1)];
                }
            }
            $decoys[] = implode(' ', $parts);
        }
        $add('¿Con qué nombre te registraste?', $name, $decoys);

        if ($last) {
            $date = $last->starts_at;
            $month = fn ($d) => ucfirst($d->copy()->locale('es')->translatedFormat('F \d\e Y'));
            $months = [];
            // Usar una ventana fija relativa al mes actual, independiente de la respuesta,
            // para no identificar la fecha correcta por ser el extremo de la lista.
            $anchor = now()->startOfMonth();
            for ($i = -12; $i <= 3; $i++) $months[] = $month($anchor->copy()->addMonths($i));
            $add($attended ? '¿En qué mes fue tu última cita atendida?' : '¿Para qué mes reservaste tu última cita?', $month($date), $months);
            $add($attended ? '¿Quién fue tu último barbero?' : '¿Qué barbero elegiste en tu última reserva?', $last->barber_display_name,
                Barber::query()->pluck('name')->all());
            $add($attended ? '¿Cuál fue el último servicio que recibiste?' : '¿Qué servicio elegiste en tu última reserva?', $last->service->name,
                Service::query()->pluck('name')->all());
            $hours = [];
            for ($hour = 8; $hour <= 21; $hour++) $hours[] = sprintf('%02d:00', $hour);
            $add($attended ? '¿En qué horario fue tu última cita atendida?' : '¿A qué hora reservaste tu última cita?', $date->format('H:i'), $hours);
            $add($attended ? '¿Qué día de la semana fue tu última visita?' : '¿Para qué día de la semana reservaste tu última cita?', ucfirst($date->copy()->locale('es')->translatedFormat('l')),
                ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo']);
        }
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
