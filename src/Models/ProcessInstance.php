<?php

declare(strict_types=1);

namespace Faest\Chronicle\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Enums\EntryType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * @property string $id
 * @property string $process_type
 * @property ?string $process_version
 * @property ?string $key
 * @property bool $active
 * @property string $status
 * @property ?string $claim_token
 * @property ?Carbon $claim_expires_at
 * @property-read ?Carbon $suspended_until
 * @property-write ?DateTimeInterface $suspended_until
 * @property ?list<string> $suspended_for_signals
 * @property array<string, mixed> $document
 * @property ?array<string, mixed> $result
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<ProcessInstance> query()
 */
class ProcessInstance extends Model
{
    use HasUlids;

    protected $table = 'process_instance';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'claim_expires_at' => 'datetime',
            'suspended_until' => 'datetime',
            'document' => 'array',
            'result' => 'array',
            'suspended_for_signals' => 'array',
        ];
    }

    /** @param array<string, mixed> $attributes */
    public function setRawAttributes(array $attributes, $sync = false): static
    {
        // Db2 can return a blank deadline for SQL NULL, which Carbon would parse as now.
        if (($attributes['suspended_until'] ?? null) === '') {
            $attributes['suspended_until'] = null;
        }

        return parent::setRawAttributes($attributes, $sync);
    }

    /** @return HasOne<JournalEntry, $this> */
    public function latestStep(): HasOne
    {
        return $this->hasOne(JournalEntry::class, 'process_instance_id')
            ->ofMany(['sequence' => 'max'], function (Builder $query): void {
                $query->whereIn('entry_type', [EntryType::Activity, EntryType::Wait, EntryType::SignalWait]);
            });
    }

    /** @param Builder<ProcessInstance> $query */
    public function scopeReadyToResume(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->where(function (Builder $query) {
                $query->whereNull('suspended_until')->whereNull('suspended_for_signals');
            })
                ->orWhere('suspended_until', '<=', now())
                ->orWhereExists($this->matchUnconsumedSignal(...));
        });
    }

    private function matchUnconsumedSignal(QueryBuilder $signals): void
    {
        $signals->selectRaw('1')
            ->from('process_journal_entry as signals')
            ->whereColumn('signals.process_instance_id', 'process_instance.id')
            ->where('signals.entry_type', 'signal')
            ->whereNull('signals.consumed_by');

        $connection = $this->getConnection();
        $driver = $connection->getDriverName();

        if (str_contains($driver, 'db2')) {
            $signals->whereRaw(<<<'SQL'
                EXISTS (
                    SELECT 1
                    FROM JSON_TABLE(
                        process_instance.suspended_for_signals,
                        'lax $[*]' COLUMNS (signal_name VARCHAR(255) PATH 'lax $')
                    ) AS awaited
                    WHERE awaited.signal_name = signals.step_key
                )
                SQL);

            return;
        }

        $signalValue = match ($driver) {
            'sqlite' => 'signals.step_key',
            'pgsql' => 'to_jsonb(signals.step_key)',
            'mysql', 'mariadb' => 'JSON_QUOTE(signals.step_key)',
            default => throw new LogicException('Unsupported database driver'),
        };

        $signals->whereJsonContains('process_instance.suspended_for_signals', $connection->raw($signalValue));
    }

    public function toHandle(): ProcessHandle
    {
        return new ProcessHandle($this->id, $this->process_type, $this->status, $this->key);
    }

    public function clearClaims(): static
    {
        $this->claim_expires_at = null;
        $this->claim_token = null;

        return $this;
    }

    public function clearSuspensionConditions(): static
    {
        $this->suspended_for_signals = null;
        $this->suspended_until = null;

        return $this;
    }

    public function failed(): static
    {
        $this->status = 'failed';

        return $this;
    }

    public function suspended(): static
    {
        $this->status = 'suspended';

        return $this;
    }
}
