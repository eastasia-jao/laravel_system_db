@extends('layouts.app')

@section('content')
<div class="container-fluid px-4 py-3" style="max-width:1500px;">
    <x-page-header class="mb-4" eyebrow="Security workspace" title="Trusted Devices" description="Approve new browser requests and revoke devices that should no longer access the inventory system." icon="fa-shield-halved" />

    <div class="alert alert-info border-0 shadow-sm">
        <i class="fa-solid fa-circle-info me-2" aria-hidden="true"></i>
        A trusted device represents one browser profile. Clearing its cookies, switching browsers, or reinstalling the browser creates a new approval request.
    </div>

    <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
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
                                            <button class="btn btn-sm btn-success" onclick="return confirm('Approve this device?')"><i class="fa-solid fa-check me-1"></i>Approve</button>
                                        </form>
                                        <form method="POST" action="{{ route('trusted-devices.reject', $device) }}">
                                            @csrf @method('PATCH')
                                            <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Reject this device request?')">Reject</button>
                                        </form>
                                    </div>
                                @elseif($device->status === 'approved')
                                    @if((int) session('trusted_device_id') === $device->id)
                                        <span class="small text-muted"><i class="fa-solid fa-location-dot me-1"></i>Current device</span>
                                    @else
                                        <form method="POST" action="{{ route('trusted-devices.revoke', $device) }}">
                                            @csrf @method('PATCH')
                                            <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Revoke this device immediately?')">Revoke</button>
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

    <div class="mt-3">{{ $devices->links() }}</div>
</div>
@endsection
