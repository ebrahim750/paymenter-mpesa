{{-- M-Pesa has no hosted checkout: the customer types the number that will receive
     the prompt, we push it, and this page polls until the callback decides. --}}
<div class="mx-auto max-w-md space-y-4">
    <h2 class="text-lg font-semibold">Pay with M-Pesa</h2>
    <p class="text-sm opacity-75">
        Invoice #{{ $invoice->id }} — KES {{ number_format((float) $total, 2) }}
    </p>

    <div id="mpesa-error" class="hidden rounded bg-red-100 p-3 text-sm text-red-800"></div>

    <form id="mpesa-form" class="space-y-3">
        <label class="block text-sm font-medium" for="mpesa-phone">M-Pesa number</label>
        <input id="mpesa-phone" name="phone" type="tel" inputmode="tel" required
               placeholder="0712 345 678" value="{{ $pending->phone ?? '' }}"
               class="w-full rounded border px-3 py-2" />
        <button id="mpesa-submit" type="submit"
                class="w-full rounded bg-green-600 px-4 py-2 font-medium text-white">
            Send payment request
        </button>
    </form>

    <div id="mpesa-pending" class="hidden rounded border border-dashed p-4 text-sm">
        <p class="font-medium">Check your phone</p>
        <p class="opacity-75">Enter your M-Pesa PIN to approve the payment. This page updates automatically.</p>
    </div>

    <div id="mpesa-failed" class="hidden rounded bg-amber-100 p-3 text-sm text-amber-900"></div>
</div>

<script>
(function () {
    const form = document.getElementById('mpesa-form');
    const submit = document.getElementById('mpesa-submit');
    const errorBox = document.getElementById('mpesa-error');
    const pendingBox = document.getElementById('mpesa-pending');
    const failedBox = document.getElementById('mpesa-failed');
    let poll = null;

    const statusUrl = @json($statusUrl);
    const initiateUrl = @json($initiateUrl);
    const csrf = '{{ csrf_token() }}';

    function showError(message) {
        errorBox.textContent = message;
        errorBox.classList.remove('hidden');
    }

    function watch() {
        if (poll) clearInterval(poll);
        pendingBox.classList.remove('hidden');
        poll = setInterval(async () => {
            const response = await fetch(statusUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const state = await response.json();

            if (state.status === 'success') {
                clearInterval(poll);
                pendingBox.classList.add('hidden');
                window.location.href = state.redirect || @json($invoiceUrl);
            }

            if (state.status === 'failed') {
                clearInterval(poll);
                pendingBox.classList.add('hidden');
                failedBox.textContent = state.description || 'The payment was not completed. You can try again.';
                failedBox.classList.remove('hidden');
                submit.disabled = false;
            }
        }, 3000);
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        errorBox.classList.add('hidden');
        failedBox.classList.add('hidden');
        submit.disabled = true;

        const response = await fetch(initiateUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ phone: form.phone.value }),
        });

        const body = await response.json().catch(() => ({}));

        if (!response.ok) {
            showError(body.error || body.message || 'Could not send the payment request.');
            submit.disabled = false;
            return;
        }

        watch();
    });

    @if ($pending)
        watch();
    @endif
})();
</script>
