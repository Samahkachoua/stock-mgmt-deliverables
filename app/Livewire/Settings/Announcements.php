<?php

namespace App\Livewire\Settings;

use App\Models\Announcement;
use App\Models\Customer;
use App\Support\Audit;
use App\Support\CompanyTime;
use App\Support\Ids;
use App\Support\Notify;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Settings › Announcements: messages shown as a banner at the top of every
 * page between a start and an end time (company time zone), to everyone,
 * staff only, or customer users (all, or one customer's). Title and message
 * in English (required) and optionally Arabic and French. Each action has its
 * own permission (AnnouncementPolicy).
 *
 * @extends MasterDataPage<Announcement>
 */
class Announcements extends MasterDataPage
{
    /** Longest title / message (same as the announcement table). */
    public const MAX = ['title' => 120, 'body' => 1000];

    public const LANGUAGES = ['en', 'ar', 'fr'];

    /** The datetime-local value format. */
    private const LOCAL = 'Y-m-d\TH:i';

    public function askDelete(string $id): void
    {
        $announcement = $this->find($id);
        $this->authorize('delete', $announcement);

        $this->askToConfirm(
            'delete', $id,
            __('confirm.delete.announcement.title', ['name' => $announcement->title_en]),
            __('confirm.delete.announcement.body'),
            __('confirm.delete.announcement.button'),
        );
    }

    protected function confirmed(string $action, string $id, string $reason): void
    {
        $action === 'delete' ? $this->delete($id) : parent::confirmed($action, $id, $reason);
    }

    private function delete(string $id): void
    {
        $announcement = $this->find($id);
        $this->authorize('delete', $announcement);

        DB::transaction(function () use ($announcement) {
            Audit::record('announcement', $announcement->id, 'DELETE', $this->snapshot($announcement), null);
            $announcement->delete();
        });

        if ($this->editing === $id) {
            $this->editing = null;
        }

        Notify::success(__('announcements.deleted', ['name' => $announcement->title_en]), on: $this);
    }

    /**
     * Customers for the "Which customer" dropdown: '' = all customer users.
     *
     * @return array<string, string>
     */
    public function customerOptions(): array
    {
        return ['' => __('announcements.all_customers')] + Customer::query()
            ->where('active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    protected function model(): string
    {
        return Announcement::class;
    }

    protected function entity(): string
    {
        return 'announcement';
    }

    protected function blank(): array
    {
        $now = CompanyTime::now()->startOfHour();

        return [
            'title_en' => '', 'body_en' => '',
            'title_ar' => '', 'body_ar' => '',
            'title_fr' => '', 'body_fr' => '',
            'style' => 'info',
            'audience' => 'all',
            'customer_id' => '',
            'starts_at' => $now->format(self::LOCAL),
            'ends_at' => $now->addDays(7)->format(self::LOCAL),
        ];
    }

    protected function rules(): array
    {
        $rules = [
            'form.style' => ['required', Rule::in(Announcement::STYLES)],
            'form.audience' => ['required', Rule::in(Announcement::AUDIENCES)],
            'form.customer_id' => ['nullable', 'integer', Rule::exists('customer', 'id')],
            'form.starts_at' => ['required', 'date_format:'.self::LOCAL],
            'form.ends_at' => ['required', 'date_format:'.self::LOCAL, 'after:form.starts_at'],
        ];

        foreach (self::LANGUAGES as $lang) {
            $required = $lang === 'en' ? 'required' : 'nullable';
            $rules['form.title_'.$lang] = [$required, 'string', 'max:'.self::MAX['title']];
            $rules['form.body_'.$lang] = [$required, 'string', 'max:'.self::MAX['body']];
        }

        return $rules;
    }

    protected function messages(): array
    {
        $messages = [
            'form.title_en.required' => __('announcements.errors.title_required'),
            'form.body_en.required' => __('announcements.errors.body_required'),
            'form.starts_at.required' => __('announcements.errors.starts_required'),
            'form.starts_at.date_format' => __('announcements.errors.date_format'),
            'form.ends_at.required' => __('announcements.errors.ends_required'),
            'form.ends_at.date_format' => __('announcements.errors.date_format'),
            'form.ends_at.after' => __('announcements.errors.ends_after_starts'),
        ];

        foreach (self::LANGUAGES as $lang) {
            $messages['form.title_'.$lang.'.max'] = __('settings.errors.too_long', ['max' => self::MAX['title']]);
            $messages['form.body_'.$lang.'.max'] = __('settings.errors.too_long', ['max' => self::MAX['body']]);
        }

        return $messages;
    }

    /**
     * Trim text; a customer only goes with "Customer users".
     */
    protected function normalize(array $form): array
    {
        foreach ($form as $field => $value) {
            if (is_string($value) && (str_starts_with($field, 'title_') || str_starts_with($field, 'body_'))) {
                $form[$field] = trim($value);
            }
        }

        if (($form['audience'] ?? '') !== 'customers' || ! Ids::valid($form['customer_id'] ?? '')) {
            $form['customer_id'] = '';
        }

        return $form;
    }

    /**
     * Times typed in the company's time zone, stored in UTC; the creator on a new one.
     */
    protected function attributes(array $data): array
    {
        $attributes = parent::attributes($data);

        foreach (['starts_at', 'ends_at'] as $field) {
            $attributes[$field] = CarbonImmutable::createFromFormat(self::LOCAL, $data[$field], CompanyTime::zone())->utc();
        }

        if ($this->editing === '') {
            $attributes['created_by'] = (string) Auth::id();
        }

        return $attributes;
    }

    /**
     * @param  Announcement  $record
     */
    protected function formFrom(Model $record): array
    {
        $form = parent::formFrom($record);
        $form['customer_id'] = (string) ($record->customer_id ?? '');
        $form['starts_at'] = CompanyTime::local($record->starts_at)?->format(self::LOCAL) ?? '';
        $form['ends_at'] = CompanyTime::local($record->ends_at)?->format(self::LOCAL) ?? '';

        return $form;
    }

    /**
     * @param  Announcement  $record
     */
    protected function snapshot(Model $record): array
    {
        $snapshot = parent::snapshot($record);
        $snapshot['starts_at'] = $record->starts_at->toIso8601String();
        $snapshot['ends_at'] = $record->ends_at->toIso8601String();

        return $snapshot;
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $like = '%'.mb_strtolower($search).'%';
        $query->where(fn (Builder $query) => $query
            ->whereRaw('lower(title_en) like ?', [$like])
            ->orWhereRaw('lower(title_ar) like ?', [$like])
            ->orWhereRaw('lower(title_fr) like ?', [$like])
            ->orWhereRaw('lower(body_en) like ?', [$like]));
    }

    /**
     * Latest start first.
     *
     * @param  Builder<Announcement>  $query
     * @return LengthAwarePaginator<int, Announcement>
     */
    protected function paginateRows(Builder $query): LengthAwarePaginator
    {
        return $query->with('customer:id,name')->orderByDesc('starts_at')->orderByDesc('id')->paginate($this->perPage());
    }

    /**
     * @param  Announcement  $record
     */
    protected function displayName(Model $record): string
    {
        return $record->title_en;
    }

    /** Scheduled / Active / Ended, as Announcement::state() decides them now. */
    protected function statuses(): array
    {
        $now = CarbonImmutable::now();

        return [
            'scheduled' => ['label' => __('announcements.states.scheduled'), 'tone' => 'transit', 'icon' => 'schedule', 'where' => fn (Builder $query) => $query->where('starts_at', '>', $now)],
            'active' => ['label' => __('announcements.states.active'), 'tone' => 'completed', 'icon' => 'campaign', 'where' => fn (Builder $query) => $query->where('starts_at', '<=', $now)->where('ends_at', '>', $now)],
            'ended' => ['label' => __('announcements.states.ended'), 'tone' => 'cancelled', 'icon' => 'history', 'where' => fn (Builder $query) => $query->where('starts_at', '<=', $now)->where('ends_at', '<=', $now)],
        ];
    }

    protected function viewName(): string
    {
        return 'livewire.settings.announcements';
    }

    protected function pageTitle(): string
    {
        return __('settings.tabs.announcements');
    }

    protected function langPrefix(): string
    {
        return 'announcements';
    }
}
