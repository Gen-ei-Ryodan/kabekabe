<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'instagram')) {
                $table->string('instagram')->nullable();
            }

            if (! Schema::hasColumn('users', 'broadcast_contact')) {
                $table->string('broadcast_contact')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columns = array_filter(['instagram', 'broadcast_contact'], fn ($column) => Schema::hasColumn('users', $column));

            if ($columns) {
                $table->dropColumn($columns);
            }
        });
    }
};
