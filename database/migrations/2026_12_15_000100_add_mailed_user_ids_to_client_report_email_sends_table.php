<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which recipients of a report-email send have already been handed
 * to the mailer, so a retried SendClientReportEmail job only mails the rest
 * instead of sending the report to everyone again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_report_email_sends', function (Blueprint $table) {
            $table->jsonb('mailed_user_ids')->nullable()->after('recipient_user_ids');
        });
    }

    public function down(): void
    {
        Schema::table('client_report_email_sends', function (Blueprint $table) {
            $table->dropColumn('mailed_user_ids');
        });
    }
};
