<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_payment_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->date('covered_month');
            $table->date('paid_at')->nullable();
            $table->string('entry_type', 20)->default('paid');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['member_id', 'covered_month']);
            $table->index(['covered_month', 'entry_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_payment_histories');
    }
};
