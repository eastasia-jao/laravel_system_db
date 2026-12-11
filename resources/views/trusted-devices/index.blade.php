@extends('layouts.app')

@section('content')
<style>
    .trusted-devices-page { width: 100% !important; max-width: 1650px !important; margin-inline: auto; }
    .trusted-devices-table-scroll { max-height: min(56vh, 520px); overflow-x: auto; overflow-y: auto; scrollbar-gutter: stable; scrollbar-width: thin; }
    .trusted-devices-table { min-width: 1080px; }
    .trusted-devices-table thead th { position: sticky; top: 0; z-index: 2; background: #f1f5f9 !important; box-shadow: inset 0 -1px 0 #dee2e6; }
    .trusted-devices-pagination .page-link { min-width: 42px; border-radius: 9px; color: #2563eb; text-align: center; }
    .trusted-devices-pagination .page-item.disabled .page-link { color: #94a3b8; background: #f8fafc; }
    .trusted-devices-page-indicator { min-width: 112px !important; color: #475569 !important; background: #fff !important; }
    .trusted-device-confirm-modal .modal-dialog { max-width: 470px; }
    .trusted-device-confirm-modal .modal-content { overflow: hidden; border: 0; border-radius: 22px; box-shadow: 0 28px 80px rgba(15, 23, 42, .28); }
    .trusted-device-confirm-modal .modal-body { padding: 2rem 2rem 1.5rem; text-align: center; }
    .trusted-device-confirm-icon { display: grid; width: 68px; height: 68px; margin: 0 auto 1rem; place-items: center; border-radius: 50%; font-size: 1.55rem; }
    .trusted-device-confirm-icon.approve { color: #047857; background: #d1fae5; }
    .trusted-device-confirm-icon.reject, .trusted-device-confirm-icon.revoke { color: #b91c1c; background: #fee2e2; }
    .trusted-device-confirm-title { margin-bottom: .55rem; color: #0f172a; font-size: 1.2rem; font-weight: 750; }
    .trusted-device-confirm-message { margin: 0; color: #64748b; font-size: .9rem; line-height: 1.6; }
    .trusted-device-confirm-modal .modal-footer { justify-content: center; gap: .65rem; padding: 1rem 1.5rem 1.35rem; border: 0; background: #f8fafc; }
    .trusted-device-confirm-modal .modal-footer .btn { min-width: 116px; border-radius: 10px; font-weight: 650; }
    @media (max-width: 575.98px) {
        .trusted-devices-page { padding-inline: .75rem !important; }
        .trusted-devices-table-scroll { max-height: 58vh; }
        .trusted-devices-pagination { align-items: stretch !important; }
        .trusted-devices-pagination nav, .trusted-devices-pagination .pagination { width: 100%; }
        .trusted-devices-pagination .page-item { flex: 1 1 0; }
        .trusted-devices-pagination .page-link { width: 100%; padding-inline: .45rem; }
        .trusted-device-confirm-modal .modal-dialog { margin: 1rem; }
        .trusted-device-confirm-modal .modal-body { padding: 1.5rem 1.25rem 1.2rem; }
        .trusted-device-confirm-modal .modal-footer { padding-inline: 1rem; }
        .trusted-device-confirm-modal .modal-footer .btn { flex: 1 1 0; min-width: 0; }
    }
</style>

<div class="container-fluid px-3 px-xl-4 py-3 trusted-devices-page">
    <x-page-header class="mb-4" eyebrow="Security workspace" title="Trusted Devices" description="Approve new browser requests and revoke devices that should no longer access the inventory system." icon="fa-shield-halved" />

    <div class="alert alert-info border-0 shadow-sm">
        <i class="fa-solid fa-circle-info me-2" aria-hidden="true"></i>
        Device trust is account-specific. Each browser profile must be approved separately for every user account. Clearing cookies, switching browsers, or reinstalling the browser creates a new approval request.
    </div>

    <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
        <div class="card-body p-0">
            <div class="table-responsive trusted-devices-table-scroll">
                <table class="table table-hover align-middle mb-0 trusted-devices-table">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-4">Device</th>
                            <th>Requested by</th>
                            <th>Network</th>
                            <th>Activity</th>
                            <th>Status</th>
                            <th class="text-end pe-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($devices as $device)
                        @php
                            $statusClass = match($device->status) {
                                'approved' => 'bg-success-subtle text-success',
                                'pending' => 'bg-warning-subtle text-warning-emphasis',
                                'rejected' => 'bg-danger-subtle text-danger',
                                default => 'bg-secondary-subtle text-secondary',
                            };
                        @endphp
                        <tr>
                            <td class="ps-4">
                                <div class="fw-semibold">{{ $device->name }}</div>
                                <div class="small text-muted">Request #{{ $device->id }}</div>
                            </td>
                            <td>
                                <div>{{ $device->requester?->name ?? 'Deleted account' }}</div>
                                <div class="small text-muted">{{ $device->requester?->employee_id ?: 'No employee ID' }}</div>
                            </td>
                            <td>
                                <div class="small">Requested: {{ $device->requested_ip ?: 'Unknown' }}</div>
                                <div class="small text-muted">Last used: {{ $device->last_used_ip ?: 'Never' }}</div>
                            </td>
                            <td>
                                <div class="small">Requested {{ $device->created_at->format('M j, Y g:i A') }}</div>
                                <div class="small text-muted">Last used {{ $device->last_used_at?->diffForHumans() ?? 'never' }}</div>
                            </td>
                            <td><span class="badge rounded-pill {{ $statusClass }} px-3 py-2">{{ ucfirst($device->status) }}</span></td>
                            <td class="text-end pe-4">
                                @if($device->status === 'pending')
                                    <div class="d-flex justify-content-end gap-2">
                                        <form method="POST" action="{{ route('trusted-devices.approve', $device) }}">
                                            @csrf @method('PATCH')
                                            <button type="button" class="btn btn-sm btn-success" data-device-confirm data-confirm-tone="approve" data-confirm-title="Approve trusted device?" data-confirm-message="Allow {{ $device->requester?->name ?? 'this staff member' }} to access the system using {{ $device->name }}?" data-confirm-label="Approve device"><i class="fa-solid fa-check me-1"></i>Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('trusted-devices.reject', $device) }}">
                                            @csrf @method('PATCH')
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-device-confirm data-confirm-tone="reject" data-confirm-title="Reject device request?" data-confirm-message="Reject the request from {{ $device->requester?->name ?? 'this staff member' }} for {{ $device->name }}? They will remain unable to access the system from this browser." data-confirm-label="Reject request">Reject</button>
                                        </form>
                                    </div>
                                @elseif($device->status === 'approved')
                                    @if((int) session('trusted_device_id') === $device->id)
                                        <span class="small text-muted"><i class="fa-solid fa-location-dot me-1"></i>Current device</span>
                                    @else
                                        <form method="POST" action="{{ route('trusted-devices.revoke', $device) }}">
                                            @csrf @method('PATCH')
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-device-confirm data-confirm-tone="revoke" data-confirm-title="Revoke trusted device?" data-confirm-message="Remove access for {{ $device->name }}? Any active session on this browser will be blocked on its next request." data-confirm-label="Revoke access">Revoke</button>
                                        </form>
                                    @endif
                                @else
                                    <span class="small text-muted">No action available</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-5">No device requests yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="trusted-devices-pagination d-flex flex-wrap justify-content-between align-items-center gap-3 mt-3">
        <div class="small text-muted">
            @if($devices->total())
                Showing {{ $devices->firstItem() }} to {{ $devices->lastItem() }} of {{ $devices->total() }} devices
            @else
                Showing 0 devices
            @endif
        </div>

        <nav aria-label="Trusted devices pagination">
            <ul class="pagination pagination-sm gap-2 mb-0">
                <li class="page-item {{ $devices->onFirstPage() ? 'disabled' : '' }}">
                    @if($devices->onFirstPage())
                        <span class="page-link" aria-disabled="true">Previous</span>
                    @else
                        <a class="page-link" href="{{ $devices->previousPageUrl() }}" rel="prev">Previous</a>
                    @endif
                </li>
                <li class="page-item disabled">
                    <span class="page-link trusted-devices-page-indicator">Page {{ $devices->currentPage() }} of {{ $devices->lastPage() }}</span>
                </li>
                <li class="page-item {{ $devices->hasMorePages() ? '' : 'disabled' }}">
                    @if($devices->hasMorePages())
                        <a class="page-link" href="{{ $devices->nextPageUrl() }}" rel="next">Next</a>
                    @else
                        <span class="page-link" aria-disabled="true">Next</span>
                    @endif
                </li>
            </ul>
        </nav>
    </div>
</div>

<div class="modal fade trusted-device-confirm-modal" id="trustedDeviceConfirmModal" tabindex="-1" aria-labelledby="trustedDeviceConfirmTitle" aria-describedby="trustedDeviceConfirmMessage" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body">
                <div class="trusted-device-confirm-icon approve" id="trustedDeviceConfirmIcon" aria-hidden="true">
                    <i class="fa-solid fa-check"></i>
                </div>
                <h2 class="trusted-device-confirm-title" id="trustedDeviceConfirmTitle">Confirm device action</h2>
                <p class="trusted-device-confirm-message" id="trustedDeviceConfirmMessage">Please confirm this trusted-device action.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" id="trustedDeviceConfirmSubmit">Confirm</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (() => {
        const modalElement = document.getElementById('trustedDeviceConfirmModal');
        const title = document.getElementById('trustedDeviceConfirmTitle');
        const message = document.getElementById('trustedDeviceConfirmMessage');
        const icon = document.getElementById('trustedDeviceConfirmIcon');
        const submitButton = document.getElementById('trustedDeviceConfirmSubmit');
        if (!modalElement || !title || !message || !icon || !submitButton || !window.bootstrap?.Modal) return;

        const modal = window.bootstrap.Modal.getOrCreateInstance(modalElement);
        const iconElement = icon.querySelector('i');
        let pendingForm = null;

        document.querySelectorAll('[data-device-confirm]').forEach(button => {
            button.addEventListener('click', () => {
                pendingForm = button.closest('form');
                const tone = button.dataset.confirmTone || 'approve';

                title.textContent = button.dataset.confirmTitle || 'Confirm device action';
                message.textContent = button.dataset.confirmMessage || 'Please confirm this trusted-device action.';
                submitButton.textContent = button.dataset.confirmLabel || 'Confirm';
                submitButton.className = `btn ${tone === 'approve' ? 'btn-success' : 'btn-danger'}`;
                icon.className = `trusted-device-confirm-icon ${tone}`;
                iconElement.className = `fa-solid ${tone === 'approve' ? 'fa-check' : tone === 'reject' ? 'fa-xmark' : 'fa-shield-halved'}`;
                modal.show();
            });
        });

        submitButton.addEventListener('click', () => {
            if (!pendingForm) return;
            submitButton.disabled = true;
            pendingForm.requestSubmit();
        });

        modalElement.addEventListener('hidden.bs.modal', () => {
            pendingForm = null;
            submitButton.disabled = false;
        });
    })();
</script>
@endpush
