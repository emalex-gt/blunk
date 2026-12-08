@if (! empty($company['logo_url']))
    <img class="logo" src="{{ $company['logo_url'] }}" alt="Logo"
        @if (filled($company['logo_original_url'] ?? null) && $company['logo_original_url'] !== $company['logo_url'])
            data-original-src="{{ $company['logo_original_url'] }}"
            onerror="if (this.dataset.originalSrc) { const original = this.dataset.originalSrc; delete this.dataset.originalSrc; this.src = original; } else { this.style.display = 'none'; }"
        @endif
    >
@endif
