<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El código de referidos se separa del de vincular cuentas: el de vincular
 * (AA 000 AAA, corto para dictarlo) pasa a `link_code` y el de referidos es
 * otro, largo y al azar. Cada invitación queda atada al email con que se
 * registró la cuenta nueva (aunque después se borre la cuenta), y el regalo
 * de quien paga premium puede aplicarse corriendo el cobro en Google Play.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('referral_code', 'link_code');
            $table->renameIndex('users_referral_code_unique', 'users_link_code_unique');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 16)->nullable()->unique()->after('link_code');
        });

        Schema::table('referrals', function (Blueprint $table) {
            $table->dropForeign(['referred_id']);
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->unsignedBigInteger('referred_id')->nullable()->change();
            $table->foreign('referred_id')->references('id')->on('users')->nullOnDelete();
            $table->char('email_hash', 64)->nullable()->unique()->after('referred_id');
        });

        Schema::table('premium_grants', function (Blueprint $table) {
            // Aplicado corriendo el próximo cobro de Google Play (quien ya paga premium).
            $table->timestamp('deferred_at')->nullable()->after('ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('premium_grants', function (Blueprint $table) {
            $table->dropColumn('deferred_at');
        });
        Schema::table('referrals', function (Blueprint $table) {
            $table->dropUnique(['email_hash']);
            $table->dropColumn('email_hash');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['referral_code']);
            $table->dropColumn('referral_code');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->renameIndex('users_link_code_unique', 'users_referral_code_unique');
            $table->renameColumn('link_code', 'referral_code');
        });
    }
};
