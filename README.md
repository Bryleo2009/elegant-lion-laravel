# Elegant Lion Barbershop · Reservas

Aplicación web mobile-first para reservas de barbería. Laravel 13 (PHP 8.3+), Vue 3 / Vite y MySQL 8+ con InnoDB.

> **Estado de entrega:** código fuente preparado para instalación. El proyecto no está desplegado ni conectado a una base de datos real. No incluye una cuenta administradora predefinida ni contraseñas públicas. Las tarifas y barberos del seeder son **ejemplos editables**, no datos oficiales.

## Instalación local

Requisitos: PHP 8.3+, Composer, Node.js 20+, MySQL 8+ (motor InnoDB), npm y extensiones PHP habituales de Laravel (`pdo_mysql`, `mbstring`, `openssl`, `xml`, etc.).

```bash
# Descomprimir este proyecto y entrar a su carpeta.
composer install
cp .env.example .env
# Configurar DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD y APP_URL en .env
php artisan key:generate
php artisan migrate --seed
php artisan admin:create admin@tudominio.com
npm install
npm run build
php artisan serve
```

- Cliente: `http://localhost:8000/`
- Personal (administradores y barberos): `http://localhost:8000/login`

`admin:create` pide una contraseña de mínimo 12 caracteres de manera interactiva. No se publica ningún usuario/contraseña por defecto.

## Funciones

**Clientes**
- Elegir servicio, barbero, día y horario que el servidor confirma libre.
- Identificarse con nombre y celular peruano de 9 dígitos.
- Confirmación inmediata y número de reserva, sin crear cuenta.
- Interfaz adaptable a móviles.

**Administrador** (sesión Laravel y autorización `is_admin`)
- Iniciar/cerrar sesión, ver agenda por día y crear citas manualmente.
- Marcar citas como completadas, canceladas o `no_show` (inasistencias).
- Registrar y archivar clientes sin borrar su historial.
- Crear/desactivar barberos, administrar servicios y precios.
- Configurar horarios semanales por barbero y bloquear/desbloquear fechas.
- Configurar varios bloques por día (por ejemplo, mañana y tarde) y el horizonte de reserva de cada barbero.
- Bloquear rangos completos de vacaciones o ausencias.
- Eliminar servicios sin historial; los servicios usados se desactivan para conservar las reservas.
- Los días bloqueados no pueden tener reservas confirmadas previamente; se devuelve HTTP 409.

**Reglas actuales**
- Cada barbero define cuántos días calendario se pueden reservar, incluyendo hoy (3 por defecto), con mínimo 60 minutos de anticipación.
- Inicio de citas cada 60 minutos (en horas exactas); duración de servicio múltiplo de 15 minutos. La duración real del servicio y los intervalos de ocupación de 15 minutos no cambian.
- Horarios del negocio por barbero, 0 = domingo a 6 = sábado.
- Horario de MySQL y aplicación en `America/Lima`; mantener coherencia de zona horaria.
- Las modificaciones del horario no cancelan una cita existente. Se debe gestionar expresamente.
- Desactivar un barbero o servicio afecta reservas nuevas, conserva historial.
- La reserva pública es instalable como aplicación móvil (PWA) desde navegadores compatibles.
- No-show/completada solo si la hora de inicio ya pasó; no se pueden marcar citas futuras.

## Cierre automático de reservas

Las citas `confirmed` pasan automáticamente a `completed` **al terminar la duración del servicio** (`ends_at`), no al iniciarse la reserva. El cambio queda auditado con `user_id = null` y una nota de cierre automático. No se modifican citas canceladas, inasistencias ni completadas manualmente. El administrador puede corregir un cierre automático a «No asistió» desde la agenda, pero no cambiar cierres manuales.

El panel de administración sincroniza los vencimientos al consultar la agenda y se actualiza cada minuto si permanece abierto. Para ejecutar el proceso incluso sin usuarios conectados, instalar el cron de Laravel Scheduler en producción:

```cron
* * * * * cd /ruta/al/proyecto && php artisan schedule:run >> /dev/null 2>&1
```

Para ejecutar una sincronización puntual: `php artisan appointments:complete-expired`. Asegurar `APP_TIMEZONE=America/Lima`. El comando es idempotente y conserva la trazabilidad. El cambio exige desplegar el código y configurar el cron en el servidor.

## Anti doble reserva: 3 capas

1. **Disponibilidad de lectura:** `GET /api/public/availability` presenta los horarios disponibles de manera informativa.
2. **Revalidación con bloqueo:** `BookingService::book()` usa `DB::transaction(...)` y `SELECT ... FOR UPDATE` sobre el barbero antes de validar agenda, horarios, bloqueos y crear la reserva. Serializa las confirmaciones que compiten por el mismo barbero.
3. **Constraint único MySQL:** `appointment_slots` tiene `UNIQUE(barber_id, day, slot_time)`. Se insertan todos los intervalos de 15 minutos ocupados para cubrir servicios de 30/45/60 minutos. Si otra operación intenta ocupar un segmento, la base rechaza el conflicto y se devuelve **HTTP 409**.

Cada solicitud incluye un UUID `idempotency_key`, único en `appointments`: volver a enviar la **misma** solicitud no genera otra cita. Si la clave se reutiliza con otros datos, se rechaza con HTTP 409. Cancelar o marcar como no asistido libera los slots, pero mantiene el registro de la cita y un evento auditable.

**Importante:** el candado transaccional requiere un motor que lo respete (InnoDB en MySQL). No sustituir por tablas MyISAM. No basta con deshabilitar el botón en Vue.

## Seguridad

- Administración protegida por sesión (`auth`) y middleware `admin` de Laravel.
- Protección CSRF incluida en todas las acciones de escritura. Las APIs usan cookies **same-origin**.
- Se limita la tasa de intentos de acceso, confirmaciones y consultas.
- Datos de clientes disponibles solo en endpoints de administrador.
- No hay panel de registro público de administradores.
- En producción, `APP_DEBUG=false`, `APP_ENV=production`, HTTPS, copias de seguridad, usuario SQL con privilegios mínimos y permisos correctos para `storage` y `bootstrap/cache`.

## Pruebas

```bash
php artisan test
php artisan route:list
npm run build
```

Las pruebas en `tests/Feature/BookingTest.php` cubren idempotencia, rechazo de horarios duplicados, solapamiento de servicios, protección UNIQUE, cancelación, no-show, bloqueo de días y autorización. **No sustituyen una prueba de carga con requests paralelos contra un MySQL real**. Ejecutarla antes de producción (p. ej. con 2 conexiones MySQL disparando requests concurrentes a la misma franja).

## Instalación servidor (Nginx + PHP-FPM)

- `root` del virtualhost debe ser `<proyecto>/public`, nunca el directorio raíz del proyecto.
- Apuntar `fastcgi_pass` al pool PHP correspondiente.
- Instalar dependencias con `composer install --no-dev --optimize-autoloader`; `npm ci` solamente si generas lockfile en tu entorno, si no `npm install && npm run build`.
- Ejecutar `php artisan migrate --force` en despliegue y `php artisan config:cache`.
- **No usar `migrate:fresh` ni `--seed` en una base con reservas reales.** El seeder es para datos iniciales.
- Fijar claves, dominio, `SESSION_SECURE_COOKIE=true` y realizar backups automáticos de MySQL.

## Estructura

```text
app/Services/BookingService.php                Reglas, bloqueos e idempotencia
app/Http/Controllers/PublicBookingController.php Reservas de clientes
app/Http/Controllers/AdminController.php        Gestión de la barbería
app/Http/Middleware/EnsureAdmin.php             Acceso privado
app/Models/                                     Modelos Eloquent
routes/web.php                                  Rutas vistas/API con sesión y CSRF
database/migrations/                            Modelo MySQL e índices únicos
database/seeders/DatabaseSeeder.php             Datos de demostración
resources/js/App.vue                            App Vue 3 responsive
resources/css/app.css                           Tema oscuro
public/logo.png                                 Logo compartido por el cliente
tests/Feature/BookingTest.php                   Tests de negocio
```

## Restricción de reservas por inasistencia

Desde Agenda, registra primero «No asistió» o «Cancelar» y luego «Restringir reservas». Cancelar o registrar una inasistencia no restringe al cliente automáticamente; el administrador decide. El historial distingue la cancelación de la inasistencia. La restricción es global, indefinida y no cancela reservas existentes. Desde Clientes se puede asignar una cita manual o habilitar nuevamente las reservas online. Las reservas manuales no levantan la restricción. Se conserva el historial de restricciones y levantamientos, con usuario, fecha y motivo. La API pública devuelve HTTP 403 con código BOOKING_RESTRICTED cuando corresponde.

Configurar el contacto central de WhatsApp con `BOOKING_CONTACT_WHATSAPP=51993819799` en .env (código de país sin + ni espacios); ejecutar `php artisan config:cache` al cambiarlo. Desplegar con `php artisan migrate --force` y reconstruir los recursos con `npm ci && npm run build`.

## Perfil del cliente (verificación limitada por historial)

Ruta pública `/perfil`. Una pregunta aleatoria con cuatro alternativas, sin cuenta ni OTP. Disponible para cualquier cliente registrado y activo, tenga o no citas. Se usa el nombre registrado incluso si no existe historial; si no hay citas atendidas pero sí reservas se usan preguntas relativas a la última reserva registrada. Nombres alternativos sintéticos, preguntas de barbero y servicio solo si hay suficientes opciones. El desafío vence a los 5 minutos, se consume con una respuesta y no cambia al recargar. Se permiten hasta dos desafíos por celular y veinte por IP cada 24 horas; abandonar un desafío también cuenta. Un número inexistente o inactivo recibe un aviso genérico de contacto; si el límite se agota se informa del exceso de intentos. El perfil muestra el nombre registrado y permite modificar únicamente ese nombre desde una sesión válida. No devuelve celular ni notas internas, ni permite modificar o cancelar citas. La cookie HttpOnly de perfil es independiente del administrador y vence a las 24 horas; el cierre de sesión revoca el token en la base.

**Límite de seguridad:** una pregunta de cuatro alternativas tiene probabilidad de acierto aleatorio del 25% por intento; el nombre real entre las opciones revela información. No equivale a verificar la titularidad del teléfono. No incorporar operaciones sensibles sin una verificación más fuerte. Las IP compartidas pueden agotar el límite; contactar por WhatsApp cuando corresponda. Usar HTTPS en producción, ejecutar migraciones y configurar el scheduler para limpieza de verificaciones.

## Fotos de barberos y conservación de historial

El panel permite editar nombre, descripción y foto (JPG, PNG o WEBP, máximo 3 MB). Las fotos se guardan en el disco local de Laravel (storage/app/private/barber-photos con la configuración predeterminada) y se sirven desde la API, sin requerir storage:link. La URL pública utiliza un identificador de archivo sin extensión para evitar que las reglas de archivos estáticos de Nginx intercepten la petición; el tipo de imagen se obtiene del archivo real. Incluir esta carpeta en los backups. Las reservas guardan barber_original_id y barber_name al crearse; la migración rellena los registros anteriores con el nombre disponible en ese momento. barber_id conserva integridad referencial mientras existe el barbero y queda NULL al eliminarlo. Se conservan las citas y los eventos; se eliminan los horarios, ausencias y slots del barbero. Las citas pendientes o en curso requieren confirmación explícita de cancelación; no se envían avisos automáticamente. El perfil muestra cinco reservas por página con total y navegación. Hacer respaldo antes de migrar; no es posible revertir la migración si existen citas de barberos eliminados.

## Avisos y precios temporales

Administración > Avisos: título, mensaje, tipo, estado habilitado y rango de fechas inclusivo, según America/Lima (configuración app.timezone). El portal de reservas y el perfil consultan los avisos al entrar y cada minuto. Administración > Precios: importe fijo por servicio y día o rango inclusivo, sin cruces activos para el mismo servicio. El precio se cotiza para la fecha de la cita y se valida de nuevo al confirmar (también en reservas manuales). Una cotización desactualizada devuelve 409 BOOKING_PRICE_CHANGED. El importe acordado se guarda en appointments.price_cents y no cambia al editar o eliminar una regla. Para reservas anteriores a la migración, el importe histórico queda NULL porque no se conoce con certeza. Ejecutar php artisan migrate y npm run build.

## Portal de barberos

Administración > Barberos > icono de escudo: crear acceso con correo único y contraseña de al menos 12 caracteres, cambiar correo, restablecer contraseña o deshabilitar acceso. Guardar revoca las sesiones anteriores. Ruta /barbero, guard de sesión barber separado de web. Solo barberos activos con acceso habilitado y cuenta no administrativa. Consultan exclusivamente su agenda por fecha, horarios y ausencias, además de cambiar su contraseña. Pueden editar sus propios horarios semanales (hasta cuatro bloques diarios, pasos de 30 minutos, sin cruces). Los cambios aplican a nuevas reservas y no cancelan citas existentes. Pueden bloquear y retirar días completos propios, por fecha o rango inclusivo, con motivo opcional. Los bloqueos de su agenda son compartidos con administración; no se admiten nuevos bloqueos con citas confirmadas. La ventana de anticipación y cambios de estado de citas permanecen bajo administración. Eliminar el barbero desvincula su cuenta y bloquea el acceso sin borrar usuarios de auditoría. Ejecutar php artisan migrate, php artisan config:clear y npm run build.

## Configuración de carga de fotografías

El límite de aplicación es 3 MiB por foto (JPG, PNG, WEBP). Configurar PHP con `file_uploads = On`, `upload_max_filesize = 5M` y `post_max_size = 10M` para permitir el multipart y sus campos. En Windows, localizar el php.ini con `php --ini`, revisar los límites con `php -i` y reiniciar `php artisan serve`. En producción aplicar los límites en el php.ini del PHP-FPM que atiende el sitio (no únicamente CLI), reiniciar/recargar el servicio y configurar `client_max_body_size 10m;` en el virtualhost Nginx. Verificar que el directorio temporal de PHP y el disco local sean escribibles. Los errores de transporte y HTTP 413 se muestran en español; cambiar Laravel por sí solo no modifica los límites del servidor.

La interfaz consulta los límites PHP efectivos en /api/admin/barbers y optimiza imágenes en el navegador antes de subirlas: lado mayor hasta 1024 px, objetivo máximo 512 KiB o el límite PHP si es menor, WebP con alternativa JPEG. Se conservan proporciones; fotos pequeñas compatibles se mantienen sin recomprimir. El archivo fuente admite hasta 25 MiB y 64 megapíxeles como límite de procesamiento. La UI muestra peso original/final, progreso y errores inline; Laravel mantiene la validación final de 3 MiB y 4096 px. Los límites de proxies externos no se pueden consultar automáticamente desde PHP; HTTP 413 se maneja en el formulario.

## Acceso unificado del personal

Administradores y barberos inician sesión en /login mediante POST /api/login. El servidor identifica el rol y redirige a /admin (administración) o /barbero (agenda y horarios propios). Se mantienen guards web y barber separados, se revoca el otro acceso al iniciar sesión y se regenera el identificador de sesión. Las vistas privadas redirigen a /login si no hay sesión o al panel correspondiente si el rol es diferente. Cierre unificado mediante POST /api/logout. El acceso de clientes sigue en /perfil. No se cambian las credenciales existentes ni se requieren migraciones.
