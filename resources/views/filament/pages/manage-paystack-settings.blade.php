<x-filament::page>
    @php($status = $this->getStatus())

    <x-filament::section>
        <x-slot name="heading">Gateway status</x-slot>
        <x-slot name="description">Live view of the Paystack configuration the site is using right now.</x-slot>

        <style>
            .tu-ps-list{display:flex;flex-direction:column}
            .tu-ps-row{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.6rem 0;border-top:1px solid var(--tu-border-soft,#ECEEF1)}
            .tu-ps-row:first-child{border-top:0}
            .tu-ps-label{font-size:.85rem;font-weight:500;color:var(--tu-text,#0B2239)}
            .tu-ps-label .hint{display:block;font-size:.72rem;font-weight:400;color:var(--tu-text-2,#667085)}
            .tu-ps-value{font-family:var(--tu-mono,ui-monospace,monospace);font-size:.8rem;color:var(--tu-text-2,#667085);background:var(--tu-surface-2,#F0EFEC);border:1px solid var(--tu-border,#E2E5E9);border-radius:6px;padding:.25rem .5rem;white-space:nowrap}
            .tu-ps-badge{display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.72rem;font-weight:600;letter-spacing:.02em}
            .tu-ps-badge.ok{background:#DCFCE7;color:#166534}
            .tu-ps-badge.off{background:#FEE2E2;color:#991B1B}
        </style>

        <div class="tu-ps-list">
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    "Pay by card" button on checkout
                    <span class="hint">Shown only when secret key and subaccount code are both set.</span>
                </div>
                <span class="tu-ps-badge {{ $status['enabled'] ? 'ok' : 'off' }}">
                    {{ $status['enabled'] ? 'Enabled' : 'Disabled' }}
                </span>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    Secret key
                    <span class="hint">Set below or in .env. Stored encrypted; never shown.</span>
                </div>
                <span class="tu-ps-badge {{ $status['secret_key_set'] ? 'ok' : 'off' }}">
                    {{ $status['secret_key_set'] ? 'Set' : 'Missing' }}
                </span>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    Public key
                    <span class="hint">Set below or in .env. Used client-side on the hosted checkout.</span>
                </div>
                <span class="tu-ps-badge {{ $status['public_key_set'] ? 'ok' : 'off' }}">
                    {{ $status['public_key_set'] ? 'Set' : 'Missing' }}
                </span>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    Webhook signing secret
                    <span class="hint">Optional — falls back to the secret key when blank.</span>
                </div>
                <span class="tu-ps-badge {{ $status['webhook_secret_set'] ? 'ok' : 'off' }}">
                    {{ $status['webhook_secret_set'] ? 'Set' : 'Using secret key' }}
                </span>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    Fallback subaccount (.env)
                    <span class="hint">Used only when the Subaccount field below is blank.</span>
                </div>
                <code class="tu-ps-value">{{ $status['env_subaccount_code'] ?? '— not set —' }}</code>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    Platform fee per transaction
                    <span class="hint">Cents. 0 means the full amount settles to the subaccount.</span>
                </div>
                <code class="tu-ps-value">{{ number_format($status['platform_fee_cents'] / 100, 2) }} ZAR</code>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">
                    Paystack processing fee carried by
                </div>
                <code class="tu-ps-value">{{ $status['fee_bearer'] }}</code>
            </div>
            <div class="tu-ps-row">
                <div class="tu-ps-label">VAT treatment on platform fee</div>
                <code class="tu-ps-value">{{ $status['vat_treatment'] }}</code>
            </div>
        </div>
    </x-filament::section>

    <form wire:submit="save" style="margin-top:1.5rem">
        {{ $this->form }}

        <div style="margin-top:1.5rem">
            <x-filament::button type="submit">
                Save changes
            </x-filament::button>
        </div>
    </form>
</x-filament::page>
