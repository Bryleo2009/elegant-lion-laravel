<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\ClientProfileController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\PortalSettingsController;
use App\Http\Controllers\BarberAccountController;
use App\Http\Controllers\BarberPortalController;
use App\Http\Controllers\StaffLoginController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app');
Route::get('/perfil', fn () => response()->view('app')->header('Cache-Control', 'private, no-store'));
Route::get('/login', [StaffLoginController::class, 'loginPage'])->name('login');
Route::get('/admin', [StaffLoginController::class, 'adminPage']);
Route::get('/barbero', [StaffLoginController::class, 'barberPage']);

Route::prefix('api')->group(function () {
    Route::post('/login', [StaffLoginController::class, 'login'])->middleware('throttle:login')->block(10,10);
    Route::post('/logout', [StaffLoginController::class, 'logout'])->block(10,10);
    Route::get('/public/announcements', [PortalSettingsController::class, 'publicAnnouncements'])->middleware('throttle:60,1');
    Route::get('/public/setup', [PublicBookingController::class, 'setup']);
    Route::get('/public/barbers/{barber}/photo/{filename}', [PublicBookingController::class, 'barberPhoto'])->where('filename', '[A-Za-z0-9._-]+');
    Route::get('/public/client-lookup', [PublicBookingController::class, 'lookupClient'])->middleware('throttle:10,1');
    Route::get('/public/availability', [PublicBookingController::class, 'availability'])->middleware('throttle:availability');
    Route::get('/public/availability-overview', [PublicBookingController::class, 'availabilityOverview'])->middleware('throttle:availability');
    Route::post('/bookings', [PublicBookingController::class, 'store'])->middleware('throttle:booking');

    Route::prefix('profile')->middleware('throttle:20,1')->group(function () {
        Route::get('/', [ClientProfileController::class, 'show']);
        Route::patch('/name', [ClientProfileController::class, 'updateName'])->middleware('throttle:5,1')->block(10, 10);
        Route::post('/challenge', [ClientProfileController::class, 'challenge'])->block(10, 10);
        Route::get('/challenge', [ClientProfileController::class, 'pending'])->block(10, 10);
        Route::post('/verify', [ClientProfileController::class, 'verify'])->block(10, 10);
        Route::post('/logout', [ClientProfileController::class, 'logout'])->block(10, 10);
    });

    Route::prefix('barber')->group(function () {
        Route::get('/session', [BarberPortalController::class, 'session'])->middleware('throttle:60,1');
        Route::get('/agenda', [BarberPortalController::class, 'agenda'])->middleware('throttle:60,1');
        Route::get('/schedules', [BarberPortalController::class, 'schedules'])->middleware('throttle:60,1');
        Route::put('/schedules', [BarberPortalController::class, 'updateSchedules'])->middleware('throttle:10,1')->block(10,10);
        Route::post('/time-offs', [BarberPortalController::class, 'timeOffStore'])->middleware('throttle:10,1')->block(10,10);
        Route::delete('/time-offs/{id}', [BarberPortalController::class, 'timeOffDestroy'])->whereNumber('id')->middleware('throttle:10,1')->block(10,10);
        Route::patch('/password', [BarberPortalController::class, 'password'])->middleware('throttle:login')->block(10,10);
    });

    Route::get('/admin/session', [AdminController::class, 'session']);
    Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
        Route::get('/appointments', [AdminController::class, 'overview']);
        Route::post('/appointments', [AdminController::class, 'manualBooking']);
        Route::patch('/appointments/{appointment}/status', [AdminController::class, 'status']);
        Route::get('/clients', [AdminController::class, 'clients']);
        Route::post('/clients', [AdminController::class, 'clientStore']);
        Route::patch('/clients/{client}', [AdminController::class, 'clientUpdate']);
        Route::get('/clients/{client}/booking-restriction', [AdminController::class, 'bookingRestrictionHistory']);
        Route::post('/clients/{client}/booking-restriction', [AdminController::class, 'restrictBooking']);
        Route::delete('/clients/{client}/booking-restriction', [AdminController::class, 'releaseBooking']);
        Route::get('/barbers', [AdminController::class, 'barbers']);
        Route::post('/barbers', [AdminController::class, 'barberStore']);
        Route::put('/barbers/{barber}/account', [BarberAccountController::class, 'save']);
        Route::patch('/barbers/{barber}', [AdminController::class, 'barberUpdate']);
        Route::delete('/barbers/{barber}', [AdminController::class, 'barberDestroy']);
        Route::get('/announcements', [PortalSettingsController::class, 'announcements']);
        Route::post('/announcements', [PortalSettingsController::class, 'saveAnnouncement']);
        Route::patch('/announcements/{id}', [PortalSettingsController::class, 'saveAnnouncement'])->whereNumber('id');
        Route::delete('/announcements/{id}', [PortalSettingsController::class, 'deleteAnnouncement'])->whereNumber('id');
        Route::get('/temporary-prices', [PortalSettingsController::class, 'prices']);
        Route::post('/temporary-prices', [PortalSettingsController::class, 'savePrice']);
        Route::patch('/temporary-prices/{id}', [PortalSettingsController::class, 'savePrice'])->whereNumber('id');
        Route::delete('/temporary-prices/{id}', [PortalSettingsController::class, 'deletePrice'])->whereNumber('id');
        Route::get('/services', [AdminController::class, 'services']);
        Route::post('/services', [AdminController::class, 'serviceStore']);
        Route::patch('/services/{service}', [AdminController::class, 'serviceUpdate']);
        Route::delete('/services/{service}', [AdminController::class, 'serviceDestroy']);
        Route::get('/schedules', [AdminController::class, 'schedules']);
        Route::put('/schedules', [AdminController::class, 'scheduleUpdate']);
        Route::post('/time-offs', [AdminController::class, 'timeOffStore']);
        Route::delete('/time-offs/{timeOff}', [AdminController::class, 'timeOffDestroy']);
    });
});
