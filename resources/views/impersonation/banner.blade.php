{{-- Shown on every page while an SSO user is impersonating the signed-in user. See ImpersonationHelper. --}}
@php($impersonator = \Ibinet\Helpers\ImpersonationHelper::impersonator())
@if ($impersonator && auth()->check())
    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 mb-3" role="alert">
        <div>
            <strong>You are impersonating {{ auth()->user()->name }}</strong> ({{ auth()->user()->nik }}).
            Everything here is done as them, and logged with your name, {{ $impersonator['name'] }}.
        </div>
        <a href="{{ route('ibinet.impersonation.leave') }}" class="btn btn-sm btn-warning">Stop impersonating</a>
    </div>
@endif
