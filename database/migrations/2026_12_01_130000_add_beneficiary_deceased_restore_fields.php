<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->string('status_before_deceased', 25)->nullable()->after('status');
            $table->timestamp('deceased_marked_at')->nullable()->after('status_before_deceased');
        });
    }

    public function down(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->dropColumn(['status_before_deceased', 'deceased_marked_at']);
        });
    }
};
