<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->unique('contact_identity', 'customers_contact_identity_unique');
        });

        Schema::table('attachments', function (Blueprint $table) {
            $table->unique('storage_key', 'attachments_storage_key_unique');
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->index('status', 'tickets_status_index');
            $table->index('due_date', 'tickets_due_date_index');
        });

        Schema::table('ticket_comments', function (Blueprint $table) {
            $table->index(
                ['ticket_id', 'visibility'],
                'ticket_comments_ticket_id_visibility_index'
            );
        });

        Schema::table('ticket_activities', function (Blueprint $table) {
            $table->index(
                ['ticket_id', 'created_at'],
                'ticket_activities_ticket_id_created_at_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('ticket_activities', function (Blueprint $table) {
            $table->dropIndex('ticket_activities_ticket_id_created_at_index');
        });

        Schema::table('ticket_comments', function (Blueprint $table) {
            $table->dropIndex('ticket_comments_ticket_id_visibility_index');
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_due_date_index');
            $table->dropIndex('tickets_status_index');
        });

        Schema::table('attachments', function (Blueprint $table) {
            $table->dropUnique('attachments_storage_key_unique');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique('customers_contact_identity_unique');
        });
    }
};
