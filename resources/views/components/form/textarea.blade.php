{{--
    Labelled multi-line text field bound to a Livewire property, with its error shown in red underneath.
    <x-form.textarea model="form.body_en" :label="__('...')" rows="4" required />
--}}
@props([
    'model',
    'label',
    'hint' => null,
    'required' => false,
    'rows' => 4,
])

@php
    $id = 'field-'.str_replace('.', '-', $model);
    $error = $errors->first($model);
    $describedBy = trim(($error ? $id.'-error ' : '').($hint ? $id.'-hint' : ''));
@endphp

<div>
    <label for="{{ $id }}" class="mb-1 block text-body font-semibold text-fg">
        {{ $label }}
        @if ($required)
            <span class="text-danger" aria-hidden="true">*</span>
        @endif
    </label>
    <textarea
        id="{{ $id }}"
        rows="{{ $rows }}"
        wire:model.blur="{{ $model }}"
        @if ($required) required @endif
        @if ($error) aria-invalid="true" @endif
        @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
        {{ $attributes->class([
            'min-h-control w-full rounded-lg border bg-card px-3 py-2 text-start text-body text-fg placeholder:text-subtle focus:outline-none focus:ring-2',
            'border-danger focus:ring-danger/20' => $error,
            'border-control focus:border-brand focus:ring-brand/20' => ! $error,
        ]) }}
    ></textarea>
    @if ($error)
        <p id="{{ $id }}-error" class="mt-1 text-body text-danger" role="alert">{{ $error }}</p>
    @endif
    @if ($hint)
        <p id="{{ $id }}-hint" class="mt-1 text-body text-muted">{{ $hint }}</p>
    @endif
</div>
