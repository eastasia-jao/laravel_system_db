<x-guest-layout>
    <div class="login-card" style="max-width:720px;max-height:88vh;overflow:auto;">
        <div class="brand-logo"><i class="fa-solid fa-user-shield" aria-hidden="true"></i><span>Privacy Notice</span></div>
        <p class="small text-muted">Last updated: December 11, 2026</p>

        <h6 class="fw-bold">Information recorded</h6>
        <p class="small text-secondary">The Art Caravan PH Inventory System records staff account details, work activity, transaction history, device/browser information, IP addresses, login events, and device approval decisions for operational security and accountability.</p>

        <h6 class="fw-bold">How the information is used</h6>
        <p class="small text-secondary">This information is used to operate the inventory system, restrict access to authorized staff and approved devices, investigate security events, maintain audit records, and protect company inventory and sales data.</p>

        <h6 class="fw-bold">Device approval</h6>
        <p class="small text-secondary">A secure random device token is stored in the approved browser. The server stores only a one-way hash of that token. Clearing browser data, using private browsing, or switching browsers may require a new approval.</p>

        <h6 class="fw-bold">Access and retention</h6>
        <p class="small text-secondary">Authorized administrators may review device requests and revoke device access. Security and activity records are retained according to the company’s operational, audit, and legal requirements. Staff should report unfamiliar login or device activity immediately.</p>

        <div class="text-center mt-4"><a href="{{ route('login') }}" class="btn btn-primary">Return to sign in</a></div>
    </div>
</x-guest-layout>
