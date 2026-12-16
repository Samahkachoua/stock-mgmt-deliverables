<?php

namespace App\Models;

use App\Models\Concerns\HasNumericKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An announcement (Settings › Announcements): a banner at the top of every
 * page from starts_at until ends_at, for everyone, staff only or customer
 * users (all of them, or one customer's). Title and message are kept per
 * language; English is required and shown when the user's language is empty.
 *
 * @property string $id
 * @property string $title_en
 * @property string|null $title_ar
 * @property string|null $title_fr
 * @property string $body_en
 * @property string|null $body_ar
 * @property string|null $body_fr
 * @property string $style info | important | success
 * @property string $audience all | staff | customers
 * @property string|null $customer_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $created_by
 */
class Announcement extends Model
{
    use HasNumericKey;

    public const STYLES = ['info', 'important', 'success'];

    public const AUDIENCES = ['all', 'staff', 'customers'];

    /** Banner colours per style: the soft status tokens (config('ui.statuses')). */
    public const TONES = ['info' => 'transit', 'important' => 'pending', 'success' => 'completed'];

    public const ICONS = ['info' => 'campaign', 'important' => 'error', 'success' => 'celebration'];

    protected $table = 'announcement';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'title_en', 'title_ar', 'title_fr',
        'body_en', 'body_ar', 'body_fr',
        'style', 'audience', 'customer_id',
        'starts_at', 'ends_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The title in the current language, or the English one. */
    public function title(): string
    {
        return $this->localized('title');
    }

    /** The message in the current language, or the English one. */
    public function body(): string
    {
        return $this->localized('body');
    }

    /** scheduled | active | ended, at this moment. */
    public function state(): string
    {
        $now = CarbonImmutable::now();

        return match (true) {
            $this->starts_at->greaterThan($now) => 'scheduled',
            $this->ends_at->lessThanOrEqualTo($now) => 'ended',
            default => 'active',
        };
    }

    /**
     * Shown now to this user: inside its time window and meant for them.
     *
     * @param  Builder<Announcement>  $query
     */
    public function scopeActiveFor(Builder $query, User $user): void
    {
        $now = CarbonImmutable::now();

        $query->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->where(function (Builder $query) use ($user) {
                $query->where('audience', 'all');

                if ($user->isCustomerUser()) {
                    $query->orWhere(fn (Builder $query) => $query
                        ->where('audience', 'customers')
                        ->where(fn (Builder $query) => $query
                            ->whereNull('customer_id')
                            ->orWhere('customer_id', $user->customer_id)));
                } else {
                    $query->orWhere('audience', 'staff');
                }
            });
    }

    private function localized(string $field): string
    {
        $locale = app()->getLocale();
        $value = in_array($locale, ['ar', 'fr'], true) ? $this->getAttribute($field.'_'.$locale) : null;

        return is_string($value) && trim($value) !== '' ? $value : (string) $this->getAttribute($field.'_en');
    }
}
