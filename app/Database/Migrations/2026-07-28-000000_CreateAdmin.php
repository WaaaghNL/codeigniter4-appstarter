<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * This migration does nothing.
 *
 * Older versions created a superadmin here with a public password. Use
 * "php spark users:create-superadmin" for a new site. The file stays,
 * because existing sites have it in their migration history.
 */
class CreateAdmin extends Migration
{
    public function up(): void
    {
    }

    public function down(): void
    {
    }
}
