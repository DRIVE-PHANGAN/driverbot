<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('LOCK TABLE vehicle_occupancies IN ACCESS EXCLUSIVE MODE');
        DB::unprepared(<<<'SQL'
            ALTER TABLE vehicle_occupancies DROP CONSTRAINT vehicle_occupancies_no_overlap;
            ALTER TABLE vehicle_occupancies ADD CONSTRAINT vehicle_occupancies_no_overlap EXCLUDE USING gist
                (vehicle_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
                WHERE (blocks_availability AND type = 'booking');
            CREATE FUNCTION vehicle_occupancy_maintenance_guard_v20261119() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                -- Serialize both kinds of writes, including direct SQL, with the
                -- same vehicle lock as booking/maintenance application services.
                -- Updating a value to itself also makes a stale REPEATABLE READ
                -- writer fail serialization instead of reading an old block set.
                UPDATE vehicles SET updated_at = updated_at WHERE id = NEW.vehicle_id;
                IF NEW.type = 'booking' AND NEW.blocks_availability THEN
                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.type = NEW.type AND OLD.blocks_availability
                            AND OLD.vehicle_id = NEW.vehicle_id
                            AND OLD.starts_at = NEW.starts_at AND OLD.ends_at = NEW.ends_at THEN
                            RETURN NEW;
                        END IF;
                    END IF;
                    IF EXISTS (SELECT 1 FROM vehicle_occupancies
                        WHERE vehicle_id = NEW.vehicle_id AND type = 'maintenance' AND blocks_availability
                        AND id IS DISTINCT FROM NEW.id AND starts_at < NEW.ends_at AND ends_at > NEW.starts_at) THEN
                        RAISE EXCEPTION 'vehicle_occupancies_no_overlap: booking overlaps maintenance' USING ERRCODE = '23P01';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            -- Trigger names run alphabetically: canonical interval bounds are
            -- computed by vehicle_occupancy_interval_before_write first.
            CREATE TRIGGER vehicle_occupancy_z_maintenance_guard BEFORE INSERT OR UPDATE ON vehicle_occupancies
                FOR EACH ROW EXECUTE FUNCTION vehicle_occupancy_maintenance_guard_v20261119();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('LOCK TABLE vehicle_occupancies IN ACCESS EXCLUSIVE MODE');
        $overlap = DB::table('vehicle_occupancies as a')->join('vehicle_occupancies as b', function ($join): void {
            $join->on('a.vehicle_id', '=', 'b.vehicle_id')->whereColumn('a.id', '<', 'b.id');
        })->where('a.blocks_availability', true)->where('b.blocks_availability', true)
            ->whereColumn('a.starts_at', '<', 'b.ends_at')->whereColumn('a.ends_at', '>', 'b.starts_at')->exists();
        if ($overlap) {
            throw new RuntimeException('Rollback would reject saved maintenance overlays. Remove them through the application or use a reviewed forward fix.');
        }
        DB::unprepared(<<<'SQL'
            DROP TRIGGER vehicle_occupancy_z_maintenance_guard ON vehicle_occupancies;
            DROP FUNCTION vehicle_occupancy_maintenance_guard_v20261119();
            ALTER TABLE vehicle_occupancies DROP CONSTRAINT vehicle_occupancies_no_overlap;
            ALTER TABLE vehicle_occupancies ADD CONSTRAINT vehicle_occupancies_no_overlap EXCLUDE USING gist
                (vehicle_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&) WHERE (blocks_availability);
            SQL);
    }
};
