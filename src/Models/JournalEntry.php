<?php

declare(strict_types=1);

namespace Chronicle\Process\Models;

use Carbon\Carbon;
use Chronicle\Process\Enums\EntryType;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $process_instance_id
 * @property ?string $description
 * @property ?array<string, mixed> $payload
 * @property ?string $payload_type
 * @property EntryType $entry_type
 * @property Carbon $recorded_at
 * @property string $step_key
 * @property ?int $sequence
 * @property ?int $attempt
 * @property ?string $consumed_by
 */
class JournalEntry extends Model
{
    use HasUlids;

    public const CREATED_AT = 'recorded_at';

    public const UPDATED_AT = null;

    protected $table = 'process_journal_entry';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'recorded_at' => 'datetime',
            'entry_type' => EntryType::class,
        ];
    }

    public static function getLastAttempt(string $instanceId, string $stepKey, int $sequence): int
    {
        return JournalEntry::query()
            ->where('process_instance_id', $instanceId)
            ->where('entry_type', EntryType::ActivityError)
            ->where('step_key', $stepKey)
            ->where('sequence', $sequence)
            ->max('attempt') ?? 0;
    }
}
