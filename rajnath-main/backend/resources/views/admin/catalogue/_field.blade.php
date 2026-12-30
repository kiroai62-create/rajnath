{{--
    Like <x-field>, but for pages with several forms that use the same field names (variants, packages,
    English and translated text). Old input and errors are shown only in the form that was submitted,
    identified by its hidden "_form" value. Pass: form, name, label, value, id; optional inputType,
    textareaRows (renders a textarea) and extra (more attributes, escaped).
--}}
@php
    $fieldMine = old('_form') === $form;
    $fieldValue = $fieldMine ? old($name, $value) : $value;
    $fieldError = $fieldMine ? $errors->first($name) : null;
@endphp
<div class="min-w-0">
    <label for="{{ $id }}" class="field-label">{{ $label }}</label>
    @if (! empty($textareaRows))
        <textarea id="{{ $id }}" name="{{ $name }}" rows="{{ $textareaRows }}" class="input" @if ($fieldError) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif @foreach ($extra ?? [] as $attrName => $attrValue) {{ $attrName }}="{{ $attrValue }}" @endforeach>{{ $fieldValue }}</textarea>
    @else
        <input id="{{ $id }}" name="{{ $name }}" type="{{ $inputType ?? 'text' }}" value="{{ $fieldValue }}" class="input" @if ($fieldError) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif @foreach ($extra ?? [] as $attrName => $attrValue) {{ $attrName }}="{{ $attrValue }}" @endforeach>
    @endif
    @if ($fieldError)<p id="{{ $id }}-error" class="field-error">{{ $fieldError }}</p>@endif
</div>
