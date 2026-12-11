<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_ads', function (Blueprint $table) {
            if (! Schema::hasColumn('partner_ads', 'pic_name')) {
                $table->string('pic_name')->nullable()->after('promo_title');
            }
            if (! Schema::hasColumn('partner_ads', 'pic_whatsapp')) {
                $table->string('pic_whatsapp', 30)->nullable()->after('pic_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('partner_ads', function (Blueprint $table) {
            $columns = array_values(array_filter(['pic_name', 'pic_whatsapp'], fn ($column) => Schema::hasColumn('partner_ads', $column)));
            if ($columns !== []) $table->dropColumn($columns);
        });
    }
};
