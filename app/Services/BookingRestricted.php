<?php
namespace App\Services;

use RuntimeException;

class BookingRestricted extends RuntimeException
{
    public const MESSAGE = 'Tus próximas reservas deben coordinarse directamente con la barbería.';
}
