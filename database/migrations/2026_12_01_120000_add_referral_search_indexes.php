<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_referrals', function (Blueprint $table) {
            $table->index('created_at', 'service_referrals_created_at_index');
            $table->index('approval_status', 'service_referrals_approval_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('service_referrals', function (Blueprint $table) {
            $table->dropIndex('service_referrals_created_at_index');
            $table->dropIndex('service_referrals_approval_status_index');
        });
    }
};
