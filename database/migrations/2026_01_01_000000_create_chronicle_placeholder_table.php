<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        $isDb2 = str_contains($driver, 'db2');
        $statuses = ['pending', 'suspended', 'running', 'failed', 'completed'];

        Schema::create('process_instance', function (Blueprint $table) use ($isDb2, $statuses) {
            $table->ulid('id')->primary();
            $table->string('process_type');
            $table->string('process_version')->nullable(true);
            $table->string('key')->nullable(true);
            $table->boolean('active')->index(true);

            if ($isDb2) {
                $table->rawColumn('status', "varchar(16) check (status in ('".implode("', '", $statuses)."'))");
            } else {
                $table->enum('status', $statuses);
            }
            $table->uuid('claim_token')->nullable(true);
            $table->timestamp('claim_expires_at')->nullable(true);
            $table->jsonb('document');
            $table->jsonb('result')->nullable(true);
            $table->timestamp('suspended_until', precision: 3)->nullable(true);
            $table->json('suspended_for_signals')->nullable(true);
            $table->timestamps();
        });

        if ($isDb2 || $driver === 'sqlite') {
            DB::statement('
                CREATE UNIQUE INDEX process_instance_active_key_unique
                ON process_instance (process_type, key)
                WHERE active = 1 AND key IS NOT NULL;
            ');
        } else {
            DB::statement('
                CREATE UNIQUE INDEX process_instance_active_key_unique
                ON process_instance ("key")
                WHERE active = true;
            ');
        }

        Schema::create('process_journal_entry', function (Blueprint $table) {
            $table->ulid('id');
            $table->primary('id');
            $table->foreignUlid('process_instance_id')
                ->index(true)
                ->nullable(false)
                ->constrained('process_instance', 'id');
            // executor managed journal entry sequence number.
            // Signals and resumes have no replay sequence.
            $table->bigInteger('sequence')->nullable(true);
            // for activity and activity errors.
            // enables attempt based retries
            $table->unsignedSmallInteger('attempt')->nullable(true);
            // operator friendly description for the entry
            $table->string('description')->nullable(true);
            // logical identifier of the step, assists with replay.
            $table->string('step_key')->nullable(false);
            // the payload
            $table->jsonb('payload')->nullable(true);
            // the payload type - used to help with deserialization
            // these come from the payload, which may be from
            // an internal, framework defined payload or a from
            // the application using the framework
            $table->string('payload_type')->nullable(true);
            // Entry types are defined by EntryType.
            $table->string('entry_type', 25)->nullable(false);
            // Links a signal to its wait entry or a resume to its failure entry.
            $table->foreignUlid('consumed_by')
                ->index(true)
                ->nullable(true)
                ->constrained('process_journal_entry', 'id');
            $table->timestamp('recorded_at', precision: 6);
        });

        DB::statement('
            CREATE UNIQUE INDEX process_journal_entry_process_launch_unique
            ON process_journal_entry (process_instance_id, entry_type)
            WHERE entry_type = \'launch\';
        ');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX process_journal_entry_process_launch_unique');
        Schema::dropIfExists('process_journal_entry');
        DB::statement('DROP INDEX process_instance_active_key_unique');
        Schema::dropIfExists('process_instance');
    }
};
