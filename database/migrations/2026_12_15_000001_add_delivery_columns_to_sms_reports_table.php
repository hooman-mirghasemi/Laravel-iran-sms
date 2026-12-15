<?php

use HoomanMirghasemi\Sms\Models\SmsReport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Additive: lets providers that return a message id (Najva) store it and its delivery status.
return new class() extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn(SmsReport::TABLE, 'provider_message_id')) {
            return;
        }

        Schema::table(SmsReport::TABLE, function (Blueprint $table) {
            $table->string('provider_message_id', 64)->nullable()->index();
            $table->string('local_id', 100)->nullable()->index();
            $table->smallInteger('delivery_status')->nullable();
            $table->timestamp('delivery_status_at')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn(SmsReport::TABLE, 'provider_message_id')) {
            return;
        }

        Schema::table(SmsReport::TABLE, function (Blueprint $table) {
            $table->dropIndex(['provider_message_id']);
            $table->dropIndex(['local_id']);
            $table->dropColumn(['provider_message_id', 'local_id', 'delivery_status', 'delivery_status_at']);
        });
    }
};
