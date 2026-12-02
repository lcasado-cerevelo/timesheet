<?php

namespace App\Support;

use App\Models\User;

/**
 * Sitio de demostración: las cuentas de ejemplo (una por rol) y lo que se protege de ellas. Todas comparten la misma contraseña conocida.
 * Solo se usa con DEMO_MODE=true (config('app.demo')); con false nada de esto se ve ni se aplica.
 */
class Demo
{
    public const PASSWORD = 'Demo-Timesheet#2026';
    public const DOMAIN = 'timesheet-demo.cerevelo.com';
    public const COMPANY_SLUG = 'demo';

    /** key => [nombre, correo, etiqueta (es), etiqueta (en)] de las cuentas de ejemplo: las mismas personas que muestra el video de la demostración. */
    public const LOGIN_ACCOUNTS = [
        'owner' => ['Marisol Vega', 'dueno@demo.cerevelo.com', 'Dueña', 'Owner'],
        'office' => ['Carlos Rivera', 'oficina@demo.cerevelo.com', 'Oficina', 'Office'],
        'employee' => ['Ana Torres', 'ana.torres@demo.cerevelo.com', 'Empleada', 'Employee'],
        'employee2' => ['Jorge Medina', 'jorge.medina@demo.cerevelo.com', 'Empleado', 'Employee'],
        'employee3' => ['Lucía Ortiz', 'lucia.ortiz@demo.cerevelo.com', 'Empleada', 'Employee'],
        'internal' => ['Patricia Colón', 'patricia.colon@demo.cerevelo.com', 'Empleada y aprobadora interna', 'Employee and internal approver'],
        'internal2' => ['Raúl Acosta', 'raul.acosta@demo.cerevelo.com', 'Empleado y aprobador interno', 'Employee and internal approver'],
        'consultant' => ['Ricardo Cruz', 'ricardo.cruz@demo.cerevelo.com', 'Consultor', 'Consultant'],
        'consultant2' => ['Sofía Méndez', 'sofia.mendez@demo.cerevelo.com', 'Consultora', 'Consultant'],
        'consultant3' => ['Héctor Rosario', 'hector.rosario@demo.cerevelo.com', 'Consultor', 'Consultant'],
        'consultant4' => ['Valeria Núñez', 'valeria.nunez@demo.cerevelo.com', 'Consultora', 'Consultant'],
        'manager' => ['Elena Robles', 'elena.robles@demo.cerevelo.com', 'Aprobadora y gerente de proyecto del cliente', 'Approver and client project manager'],
        'external' => ['Nelson Báez', 'nelson.baez@demo.cerevelo.com', 'Aprobador del cliente', 'Client approver'],
        'external2' => ['Gloria Pagán', 'gloria.pagan@demo.cerevelo.com', 'Aprobadora del cliente', 'Client approver'],
    ];

    /** La contraseña de las cuentas de ejemplo: la de DEMO_PASSWORD en el .env, o la de ejemplo si no se puso ninguna. */
    public static function password(): string
    {
        $custom = (string) config('app.demo_password');
        return $custom !== '' ? $custom : self::PASSWORD;
    }

    /** ¿Es una cuenta de ejemplo? (una de las personas de la demo) */
    public static function isExample(?string $email): bool
    {
        return $email !== null && in_array(strtolower($email), array_map('strtolower', array_column(self::LOGIN_ACCOUNTS, 1)), true);
    }

    /** La pantalla de entrada ya no trae botones de acceso rápido: cada persona entra con su correo y la contraseña que se le dio. */
    public static function publicAccounts(): array
    {
        return [];
    }

    /** En demostración, las cuentas de ejemplo no cambian su contraseña (ni se la anulan con un reseteo o una invitación). */
    public static function guardPassword(User $user): void
    {
        if (config('app.demo') && self::isExample($user->email)) {
            abort(403, __('En la demostración no se puede cambiar la contraseña de las cuentas de ejemplo.'));
        }
    }
}
