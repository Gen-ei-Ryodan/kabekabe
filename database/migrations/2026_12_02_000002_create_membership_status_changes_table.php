<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->timestamp('changed_at')->useCurrent();
            $table->index(['changed_at', 'from_status', 'to_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_status_changes');
    }
};
