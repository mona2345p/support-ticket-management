<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ticket_activities_no_update
BEFORE UPDATE ON ticket_activities
BEGIN
    SELECT RAISE(ABORT, 'Ticket activity records are immutable and cannot be updated.');
END;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ticket_activities_no_delete
BEFORE DELETE ON ticket_activities
BEGIN
    SELECT RAISE(ABORT, 'Ticket activity records are immutable and cannot be deleted.');
END;
SQL);

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ticket_activities_no_update
BEFORE UPDATE ON ticket_activities
FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket activity records are immutable and cannot be updated.'
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ticket_activities_no_delete
BEFORE DELETE ON ticket_activities
FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket activity records are immutable and cannot be deleted.'
SQL);

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prevent_ticket_activity_mutation()
RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'Ticket activity records are immutable and cannot be %', lower(TG_OP);
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ticket_activities_no_update
BEFORE UPDATE ON ticket_activities
FOR EACH ROW
EXECUTE FUNCTION prevent_ticket_activity_mutation();
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER ticket_activities_no_delete
BEFORE DELETE ON ticket_activities
FOR EACH ROW
EXECUTE FUNCTION prevent_ticket_activity_mutation();
SQL);
        }
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS ticket_activities_no_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS ticket_activities_no_delete;');

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS ticket_activities_no_update;');
            DB::unprepared('DROP TRIGGER IF EXISTS ticket_activities_no_delete;');

            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS ticket_activities_no_update ON ticket_activities;');
            DB::unprepared('DROP TRIGGER IF EXISTS ticket_activities_no_delete ON ticket_activities;');
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_ticket_activity_mutation();');
        }
    }
};
