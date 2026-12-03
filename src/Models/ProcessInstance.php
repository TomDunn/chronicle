<?php

declare(strict_types=1);

namespace Chronicle\Process\Models;

use Carbon\Carbon;
use Chronicle\Process\Data\ProcessHandle;
use Chronicle\Process\Enums\EntryType;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    /** @return HasOne<JournalEntry, $this> */
    public function latestStep(): HasOne
    {
        return $this->hasOne(JournalEntry::class, 'process_instance_id')
            ->ofMany(['sequence' => 'max'], function (Builder $query): void {
                $query->whereIn('entry_type', [EntryType::Activity, EntryType::Wait, EntryType::SignalWait]);
            });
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
