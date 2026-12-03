<?php

use App\Domain\Availability\ValueObjects\RentalInterval;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE vehicle_occupancies IN ACCESS EXCLUSIVE MODE');
        }
        Schema::table('vehicle_occupancies', function (Blueprint $table): void {
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->string('interval_precision', 16)->nullable();
        });
        DB::table('vehicle_occupancies as occupancy')->leftJoin('bookings as booking', 'booking.id', '=', 'occupancy.booking_id')
            ->select('occupancy.id', 'occupancy.starts_on', 'occupancy.ends_on', 'occupancy.type', 'booking.pickup_time', 'booking.return_time')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $interval = RentalInterval::fromDates((string) $row->starts_on, (string) $row->ends_on,
                        $row->pickup_time, $row->return_time, $row->type === 'maintenance');
                    DB::table('vehicle_occupancies')->where('id', $row->id)->update($interval->attributes());
                }
            }, 'occupancy.id', 'id');
        Schema::table('vehicle_occupancies', function (Blueprint $table): void {
            $table->timestampTz('starts_at')->nullable(false)->change();
            $table->timestampTz('ends_at')->nullable(false)->change();
            $table->string('interval_precision', 16)->nullable(false)->change();
            $table->index(['vehicle_id', 'starts_at', 'ends_at'], 'vehicle_occupancies_timestamp_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            // The table remains exclusively locked for the entire transaction.
            // Direct SQL writes get the same canonical bounds as model writes.
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION vehicle_occupancy_interval_v20261106() RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE pickup_value time; return_value time;
                BEGIN
                    IF NEW.type = 'booking' AND NEW.booking_id IS NOT NULL THEN
                        SELECT pickup_time, return_time INTO pickup_value, return_value FROM bookings WHERE id = NEW.booking_id;
                    END IF;
                    IF NEW.type = 'booking' AND pickup_value IS NOT NULL AND return_value IS NOT NULL THEN
                        NEW.starts_at := (NEW.starts_on + pickup_value) AT TIME ZONE 'Asia/Bangkok';
                        NEW.ends_at := (NEW.ends_on + return_value) AT TIME ZONE 'Asia/Bangkok';
                        NEW.interval_precision := 'exact';
                    ELSE
                        NEW.starts_at := NEW.starts_on::timestamp AT TIME ZONE 'Asia/Bangkok';
                        NEW.ends_at := (NEW.ends_on + 1)::timestamp AT TIME ZONE 'Asia/Bangkok';
                        NEW.interval_precision := CASE WHEN NEW.type = 'maintenance' THEN 'maintenance' ELSE 'conservative' END;
                    END IF;
                    RETURN NEW;
                END $$;
                CREATE TRIGGER vehicle_occupancy_interval_before_write BEFORE INSERT OR UPDATE ON vehicle_occupancies
                FOR EACH ROW EXECUTE FUNCTION vehicle_occupancy_interval_v20261106();
                CREATE FUNCTION booking_occupancy_dates_v20261106() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    UPDATE vehicle_occupancies SET vehicle_id = NEW.vehicle_id,
                        starts_on = NEW.starts_on, ends_on = NEW.ends_on WHERE booking_id = NEW.id;
                    RETURN NEW;
                END $$;
                CREATE TRIGGER booking_occupancy_dates_after_write AFTER UPDATE OF vehicle_id, starts_on, ends_on, pickup_time, return_time ON bookings
                FOR EACH ROW EXECUTE FUNCTION booking_occupancy_dates_v20261106();
                ALTER TABLE vehicle_occupancies ADD CONSTRAINT vehicle_occupancies_interval_check
                CHECK (ends_at > starts_at AND interval_precision IN ('exact','conservative','maintenance'));
                ALTER TABLE vehicle_occupancies DROP CONSTRAINT vehicle_occupancies_no_overlap;
                ALTER TABLE vehicle_occupancies ADD CONSTRAINT vehicle_occupancies_no_overlap EXCLUDE USING gist
                (vehicle_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&) WHERE (blocks_availability);
                ALTER TABLE booking_price_snapshots DROP CONSTRAINT booking_price_snapshots_source_check;
                ALTER TABLE booking_price_snapshots ADD CONSTRAINT booking_price_snapshots_source_check
                CHECK (pricing_source IN ('automatic','manual_override','extension'));
                SQL);
        }

        Schema::table('bookings', function (Blueprint $table): void {
            $table->boolean('historical_entry')->default(false);
            $table->timestampTz('historical_recorded_at')->nullable();
        });
        Schema::create('booking_extensions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->foreignId('base_price_snapshot_id')->constrained('booking_price_snapshots')->restrictOnDelete();
            $table->foreignId('result_price_snapshot_id')->unique()->constrained('booking_price_snapshots')->restrictOnDelete();
            $table->date('previous_ends_on');
            $table->time('previous_return_time')->nullable();
            $table->date('ends_on');
            $table->time('return_time')->nullable();
            $table->unsignedBigInteger('surcharge');
            $table->string('reason', 1000);
            $table->foreignId('actor_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('actor_name', 255);
            $table->timestampsTz();
            $table->unique(['booking_id', 'idempotency_key']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE booking_extensions ADD CONSTRAINT booking_extensions_surcharge_check CHECK (surcharge >= 0)');
        }
    }

    public function down(): void
    {
        if (DB::table('audit_logs')->where('action', 'pricing_calendar.global_activated')->exists()
            || DB::table('booking_extensions')->exists() || DB::table('bookings')->where('historical_entry', true)->exists()
            || DB::table('booking_price_snapshots')->where('pricing_source', 'extension')->exists()) {
            throw new RuntimeException('Rollback would discard historical/extension semantics; use a reviewed forward fix.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE vehicle_occupancies IN ACCESS EXCLUSIVE MODE');
        }
        $conflict = DB::table('vehicle_occupancies as first')->join('vehicle_occupancies as second', function ($join): void {
            $join->on('first.vehicle_id', '=', 'second.vehicle_id')->whereColumn('first.id', '<', 'second.id');
        })->where('first.blocks_availability', true)->where('second.blocks_availability', true)
            ->whereColumn('first.starts_on', '<=', 'second.ends_on')->whereColumn('first.ends_on', '>=', 'second.starts_on')->exists();
        if ($conflict) {
            throw new RuntimeException('Rollback would reject valid same-day handovers under the old date constraint.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER vehicle_occupancy_interval_before_write ON vehicle_occupancies;
                DROP TRIGGER booking_occupancy_dates_after_write ON bookings;
                DROP FUNCTION booking_occupancy_dates_v20261106();
                DROP FUNCTION vehicle_occupancy_interval_v20261106();
                ALTER TABLE vehicle_occupancies DROP CONSTRAINT vehicle_occupancies_no_overlap;
                ALTER TABLE vehicle_occupancies DROP CONSTRAINT vehicle_occupancies_interval_check;
                ALTER TABLE vehicle_occupancies ADD CONSTRAINT vehicle_occupancies_no_overlap EXCLUDE USING gist
                (vehicle_id WITH =, daterange(starts_on, ends_on + 1, '[)') WITH &&) WHERE (blocks_availability);
                ALTER TABLE booking_price_snapshots DROP CONSTRAINT booking_price_snapshots_source_check;
                ALTER TABLE booking_price_snapshots ADD CONSTRAINT booking_price_snapshots_source_check
                CHECK (pricing_source IN ('automatic','manual_override'));
                SQL);
        }
        Schema::drop('booking_extensions');
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['historical_entry', 'historical_recorded_at']));
        Schema::table('vehicle_occupancies', function (Blueprint $table): void {
            $table->dropIndex('vehicle_occupancies_timestamp_index');
            $table->dropColumn(['starts_at', 'ends_at', 'interval_precision']);
        });
    }
};
