<div id="bulkDeleteModal" class="modal-backdrop hidden">
    <div class="modal-panel max-w-md" role="dialog" aria-modal="true" aria-labelledby="bulkDeleteTitle">
        <div class="modal-header">
            <div class="modal-title" id="bulkDeleteTitle">{{ $title }}</div>
            <button type="button" class="btn-icon" onclick="closeBulkDeleteModal()" aria-label="Tutup">
                <span class="cc-icon">close</span>
            </button>
        </div>

        <form action="{{ $action }}" method="POST" onsubmit="return confirmBulkDeleteSubmit(event)">
            @csrf
            @method('DELETE')

            <div class="modal-body space-y-3">
                <p class="text-sm text-slate-700">
                    Total: <strong>{{ $total }}</strong> {{ $subject }} akan dihapus permanen.
                </p>
                <p class="text-xs font-medium text-red-600">Tindakan ini tidak dapat dibatalkan.</p>

                <div>
                    <label class="form-label" for="bulkDeleteConfirmation">Ketik <strong>HAPUS SEMUA</strong> untuk melanjutkan.</label>
                    <input type="text"
                           name="confirmation"
                           id="bulkDeleteConfirmation"
                           class="form-input"
                           autocomplete="off"
                           required>
                    <p id="bulkDeleteError" class="mt-1.5 text-xs font-medium text-red-600 hidden" role="alert"></p>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeBulkDeleteModal()">Batal</button>
                <button type="submit" id="bulkDeleteSubmit" class="btn btn-danger">Hapus Semua</button>
            </div>
        </form>
    </div>
</div>

<script>
    let bulkDeleteInvoker = null;

    function openBulkDeleteModal() {
        const modal = document.getElementById('bulkDeleteModal');
        if (!modal) return;

        bulkDeleteInvoker = document.activeElement;

        const input = document.getElementById('bulkDeleteConfirmation');
        const error = document.getElementById('bulkDeleteError');
        const submit = document.getElementById('bulkDeleteSubmit');

        if (input) input.value = '';
        if (error) {
            error.textContent = '';
            error.classList.add('hidden');
        }
        if (submit) {
            submit.disabled = false;
            submit.textContent = 'Hapus Semua';
        }

        modal.classList.remove('hidden');
        modal.classList.add('flex');

        if (input) input.focus();
    }

    function closeBulkDeleteModal() {
        const modal = document.getElementById('bulkDeleteModal');
        if (!modal) return;

        modal.classList.add('hidden');
        modal.classList.remove('flex');

        if (bulkDeleteInvoker && typeof bulkDeleteInvoker.focus === 'function') {
            bulkDeleteInvoker.focus();
        }
        bulkDeleteInvoker = null;
    }

    function confirmBulkDeleteSubmit(event) {
        const input = document.getElementById('bulkDeleteConfirmation');
        const error = document.getElementById('bulkDeleteError');
        const submit = document.getElementById('bulkDeleteSubmit');

        if (!input || input.value !== 'HAPUS SEMUA') {
            event.preventDefault();

            if (error) {
                error.textContent = 'Konfirmasi harus HAPUS SEMUA.';
                error.classList.remove('hidden');
            }
            if (input) input.focus();

            return false;
        }

        if (submit) {
            submit.disabled = true;
            submit.textContent = 'Menghapus…';
        }

        return true;
    }
</script>
