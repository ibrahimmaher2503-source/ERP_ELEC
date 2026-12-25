<x-ui.validation-summary />
@if(session('workshop_notice'))<flux:callout variant="success" class="erp-feedback--success" role="status">{{ session('workshop_notice') }}</flux:callout>@endif
