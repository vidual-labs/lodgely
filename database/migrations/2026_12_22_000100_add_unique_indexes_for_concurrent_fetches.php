<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Unique indexes so two overlapping fetches (the scheduled run and a manual
 * "Fetch" / "Fetch data now" click) cannot write the same row twice.
 *
 * - leads: (tenant_id, source, external_id) only had a plain index, and
 *   LeadIngestor checks for an existing row before its insert, so both
 *   fetches could insert the same submission.
 * - ad_spend_reports / ad_creative_reports: the existing unique indexes
 *   include the nullable client_name, and Postgres treats NULLs as distinct,
 *   so rows of the default connector (client_name NULL) were not covered and
 *   spend could be counted twice. Same fix as ad_platform_settings_default_unique.
 *
 * Rows that already break these rules are cleaned up first: a repeated
 * external_id is cleared on every lead but the oldest (the leads stay), and
 * a repeated metrics snapshot keeps only its newest row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'UPDATE leads SET external_id = NULL '.
            'WHERE external_id IS NOT NULL AND EXISTS ('.
            'SELECT 1 FROM leads older WHERE older.tenant_id = leads.tenant_id '.
            'AND older.source = leads.source AND older.external_id = leads.external_id AND older.id < leads.id)'
        );
        DB::statement(
            'CREATE UNIQUE INDEX leads_external_id_unique ON leads (tenant_id, source, external_id) '.
            'WHERE external_id IS NOT NULL'
        );

        DB::statement(
            'DELETE FROM ad_spend_reports WHERE client_name IS NULL AND EXISTS ('.
            'SELECT 1 FROM ad_spend_reports newer WHERE newer.client_name IS NULL '.
            'AND newer.tenant_id = ad_spend_reports.tenant_id AND newer.platform = ad_spend_reports.platform '.
            'AND newer.date = ad_spend_reports.date AND newer.campaign_id = ad_spend_reports.campaign_id '.
            'AND newer.id > ad_spend_reports.id)'
        );
        DB::statement(
            'CREATE UNIQUE INDEX asr_unique_snapshot_default ON ad_spend_reports (tenant_id, platform, date, campaign_id) '.
            'WHERE client_name IS NULL'
        );

        DB::statement(
            'DELETE FROM ad_creative_reports WHERE client_name IS NULL AND EXISTS ('.
            'SELECT 1 FROM ad_creative_reports newer WHERE newer.client_name IS NULL '.
            'AND newer.tenant_id = ad_creative_reports.tenant_id AND newer.platform = ad_creative_reports.platform '.
            'AND newer.date = ad_creative_reports.date AND newer.dimension = ad_creative_reports.dimension '.
            'AND newer.external_id = ad_creative_reports.external_id AND newer.id > ad_creative_reports.id)'
        );
        DB::statement(
            'CREATE UNIQUE INDEX acr_unique_snapshot_default ON ad_creative_reports '.
            '(tenant_id, platform, date, dimension, external_id) WHERE client_name IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS acr_unique_snapshot_default');
        DB::statement('DROP INDEX IF EXISTS asr_unique_snapshot_default');
        DB::statement('DROP INDEX IF EXISTS leads_external_id_unique');
    }
};
