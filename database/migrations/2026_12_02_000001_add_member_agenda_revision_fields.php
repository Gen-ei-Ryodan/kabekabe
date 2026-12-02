<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('community_infos', function (Blueprint $table) {
            if (! Schema::hasColumn('community_infos', 'expires_at')) {
                $table->date('expires_at')->nullable()->after('event_date');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'is_pengurus')) {
                $table->boolean('is_pengurus')->default(false)->after('is_household');
            }
        });

        Schema::table('partners', function (Blueprint $table) {
            if (! Schema::hasColumn('partners', 'is_primary_member_business')) {
                $table->boolean('is_primary_member_business')->default(false)->index()->after('member_user_id');
            }
        });

        // Tandai satu usaha pertama untuk setiap member lama dan samakan masa
        // berlakunya dengan masa aktif membership saat ini.
        $primaryByMember = [];
        DB::table('partners')
            ->whereNotNull('member_user_id')
            ->orderBy('id')
            ->select('id', 'member_user_id')
            ->get()
            ->each(function ($partner) use (&$primaryByMember) {
                if (isset($primaryByMember[$partner->member_user_id])) {
                    return;
                }

                $primaryByMember[$partner->member_user_id] = true;
                $expiry = DB::table('memberships')
                    ->where('member_id', $partner->member_user_id)
                    ->value('expires_at');

                DB::table('partners')
                    ->where('id', $partner->id)
                    ->update([
                        'is_primary_member_business' => true,
                        'expires_at' => $expiry,
                    ]);

                if ($expiry) {
                    $limit = substr($expiry, 0, 10);
                    DB::table('promos')
                        ->where('partner_id', $partner->id)
                        ->whereDate('end_date', '>', $limit)
                        ->update(['end_date' => $limit]);
                    DB::table('partner_ads')
                        ->where('partner_id', $partner->id)
                        ->whereDate('end_date', '>', $limit)
                        ->update(['end_date' => $limit]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            if (Schema::hasColumn('partners', 'is_primary_member_business')) {
                $table->dropIndex(['is_primary_member_business']);
                $table->dropColumn('is_primary_member_business');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'is_pengurus')) {
                $table->dropColumn('is_pengurus');
            }
        });

        Schema::table('community_infos', function (Blueprint $table) {
            if (Schema::hasColumn('community_infos', 'expires_at')) {
                $table->dropColumn('expires_at');
            }
        });
    }
};
