<?php

namespace App\Livewire\Settings;

use App\Models\Customer;
use App\Models\CustomerStorageEmail;
use App\Support\StorageStatuses;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Settings › Storage emails: per customer, a warehouse address and the item
 * storage statuses it handles (one or more). When an Order of that customer
 * is confirmed, each address gets the Delivery note PDF with only the lines of
 * its statuses (App\Support\Deliveries\StorageEmailNotifier). Taken out of use,
 * never deleted; a row stays with the customer it was created for.
 *
 * @extends MasterDataPage<CustomerStorageEmail>
 */
class StorageEmails extends MasterDataPage
{
    protected function model(): string
    {
        return CustomerStorageEmail::class;
    }

    protected function entity(): string
    {
        return 'customer_storage_email';
    }

    protected function blank(): array
    {
        return ['customer_id' => '', 'email' => '', 'storage_statuses' => [], 'active' => true];
    }

    protected function rules(): array
    {
        return [
            'form.customer_id' => ['required', 'integer', 'exists:customer,id'],
            // One row per customer per email (stored lower case; the database checks it too).
            'form.email' => ['required', 'string', 'max:320', 'email', Rule::unique('customer_storage_email', 'email')
                ->where('customer_id', $this->form['customer_id'] ?? null)
                ->ignore($this->editing ?: null)],
            'form.storage_statuses' => ['required', 'array', 'min:1'],
            'form.storage_statuses.*' => ['string', Rule::in(array_keys(StorageStatuses::all()))],
            'form.active' => ['boolean'],
        ];
    }

    protected function messages(): array
    {
        return [
            'form.customer_id.required' => __('settings.storage_emails.errors.customer_required'),
            'form.customer_id.integer' => __('settings.storage_emails.errors.customer_required'),
            'form.customer_id.exists' => __('settings.storage_emails.errors.customer_required'),
            'form.email.required' => __('settings.storage_emails.errors.email_required'),
            'form.email.email' => __('settings.storage_emails.errors.email_invalid'),
            'form.email.max' => __('settings.errors.too_long', ['max' => 320]),
            'form.email.unique' => __('settings.storage_emails.errors.email_taken'),
            'form.storage_statuses.required' => __('settings.storage_emails.errors.statuses_required'),
            'form.storage_statuses.array' => __('settings.storage_emails.errors.statuses_required'),
            'form.storage_statuses.min' => __('settings.storage_emails.errors.statuses_required'),
            'form.storage_statuses.*.string' => __('settings.storage_emails.errors.status_unknown'),
            'form.storage_statuses.*.in' => __('settings.storage_emails.errors.status_unknown'),
        ];
    }

    /**
     * @param  CustomerStorageEmail  $record
     */
    protected function check(Model $record, array $data): array
    {
        if ($record->exists && $record->customer_id !== (string) $data['customer_id']) {
            return ['customer_id' => __('settings.storage_emails.errors.customer_fixed')];
        }

        return [];
    }

    /**
     * The email is kept trimmed and lower case, so "Frozen@WH.com " and
     * "frozen@wh.com" are the same address.
     */
    protected function normalize(array $form): array
    {
        $form = parent::normalize($form);

        if (is_string($form['email'] ?? null)) {
            $form['email'] = mb_strtolower(trim($form['email']));
        }

        return $form;
    }

    /**
     * Statuses saved once each, in the storage statuses' display order.
     */
    protected function attributes(array $data): array
    {
        $data = parent::attributes($data);
        $chosen = array_map('strval', (array) ($data['storage_statuses'] ?? []));
        $data['storage_statuses'] = array_values(array_intersect(array_keys(StorageStatuses::all()), $chosen));

        return $data;
    }

    protected function applySearch(Builder $query, string $search): void
    {
        $like = '%'.mb_strtolower($search).'%';
        $query->where(fn (Builder $query) => $query
            ->whereRaw('lower(customer_storage_email.email) like ?', [$like])
            ->orWhereHas('customer', fn (Builder $customer) => $customer->whereRaw('lower(name) like ?', [$like])));
    }

    protected function paginateRows(Builder $query): LengthAwarePaginator
    {
        return $query->with('customer')
            ->join('customer', 'customer.id', '=', 'customer_storage_email.customer_id')
            ->orderBy('customer.name')
            ->orderBy('customer_storage_email.email')
            ->orderBy('customer_storage_email.id')
            ->select('customer_storage_email.*')
            ->paginate($this->perPage());
    }

    protected function formFrom(Model $record): array
    {
        return ['customer_id' => (string) $record->getAttribute('customer_id'), 'storage_statuses' => (array) $record->getAttribute('storage_statuses')]
            + parent::formFrom($record);
    }

    /**
     * @param  CustomerStorageEmail  $record
     */
    protected function displayName(Model $record): string
    {
        return $record->email;
    }

    public function render(): View
    {
        return parent::render()
            ->with('customers', Customer::orderBy('name')->pluck('name', 'id')->all())
            ->with('statuses', StorageStatuses::options());
    }

    protected function viewName(): string
    {
        return 'livewire.settings.storage-emails';
    }

    protected function pageTitle(): string
    {
        return __('settings.tabs.storage_emails');
    }

    protected function langPrefix(): string
    {
        return 'settings.storage_emails';
    }
}
