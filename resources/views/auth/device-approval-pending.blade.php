<x-guest-layout>
    <div class="login-card text-center">
        <div class="brand-logo">
            <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
            <span>Device Approval</span>
        </div>

        <div class="mx-auto mb-3 d-grid place-items-center rounded-circle bg-warning-subtle text-warning-emphasis" style="width:64px;height:64px;font-size:1.5rem;place-items:center;">
            <i class="fa-solid fa-hourglass-half" aria-hidden="true"></i>
        </div>

        <h5 class="fw-bold text-dark">Waiting for administrator approval</h5>
        <p class="small text-muted mb-4">
            Your credentials were accepted, but this browser cannot open the inventory system until an administrator approves it.
        </p>

        <div class="text-start border rounded-3 bg-light p-3 mb-3">
            <div class="small text-muted mb-1">Device request #{{ $device->id }}</div>
            <div class="fw-semibold text-dark">{{ $device->name }}</div>
            <div class="small text-muted mt-1">Requested {{ $device->created_at->diffForHumans() }}</div>
        </div>

        <form method="POST" action="{{ route('device-approval.name') }}" class="text-start mb-3">
            @csrf
            @method('PATCH')
            <label for="device_name" class="form-label small fw-semibold text-secondary">Recognizable device name</label>
            <div class="input-group">
                <input id="device_name" name="name" class="form-control" maxlength="120" value="{{ old('name', $device->name) }}" required>
                <button class="btn btn-outline-primary" type="submit">Update</button>
            </div>
            @error('name')<div class="small text-danger mt-1">{{ $message }}</div>@enderror
        </form>

        <a href="{{ route('device-approval.pending') }}" class="btn btn-primary w-100 mb-2">
            <i class="fa-solid fa-rotate me-1" aria-hidden="true"></i>Check approval status
        </a>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn btn-link text-secondary text-decoration-none small">Sign out</button>
        </form>

        <p class="small text-muted mt-3 mb-0">This page checks automatically every 10 seconds.</p>
        <p class="small mt-2 mb-0"><a href="{{ route('privacy') }}" class="text-blue">Privacy notice</a></p>
    </div>

    <script>
        window.setTimeout(() => window.location.reload(), 10000);
    </script>
</x-guest-layout>
