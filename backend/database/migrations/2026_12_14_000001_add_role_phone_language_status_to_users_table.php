<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Codes from packages/shared/src/codes/roles.json
            $table->string('role', 20)->default('player')->index()->after('email');
            $table->string('phone', 32)->nullable()->unique()->after('role');
            $table->string('language', 8)->default('fr')->after('phone');
            $table->string('status', 20)->default('active')->after('language'); // active|suspended
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'phone', 'language', 'status']);
        });
    }
};
