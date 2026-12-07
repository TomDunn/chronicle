<?php

declare(strict_types=1);

namespace Faest\Chronicle\Models;

use Carbon\Carbon;
use Faest\Chronicle\Enums\EntryType;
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

    protected $dateFormat = 'Y-m-d H:i:s.u';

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
            'sequence' => 'int',
            'attempt' => 'int',
        ];
    }

    /** @param array<string, mixed> $attributes */
    public function setRawAttributes(array $attributes, $sync = false): static
    {
        // Db2's ODBC driver can hydrate a SQL NULL after a CLOB as an empty string.
        if (($attributes['consumed_by'] ?? null) === '') {
            $attributes['consumed_by'] = null;
        }

        return parent::setRawAttributes($attributes, $sync);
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
