<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @vite('resources/js/app.js')

    <title>Login | Art Caravan Inventory</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}?v=art-caravan">
    <link rel="shortcut icon" href="{{ asset('favicon.svg') }}?v=art-caravan">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <meta name="theme-color" content="#3b82f6">

    <!-- Bootstrap 5 CSS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <!-- FontAwesome for eye/password visibility icon -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <style>
        body {
            /* Minimalist aesthetic light-blue gradient */
            background: linear-gradient(135deg, #e0f2fe 0%, #e0e7ff 100%);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0;
        }
        .login-card {
            background: #ffffff;
            border: none;
            border-radius: 16px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.05), 0 8px 10px -6px rgba(0, 0, 0, 0.05);
            width: 100%;
            max-width: 420px;
            padding: 40px;
        }
        .brand-logo {
            color: #3b82f6; /* Modern clean blue */
            font-size: 24px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin-bottom: 20px;
            letter-spacing: -0.5px;
        }
        .btn-blue {
            background-color: #3b82f6;
            border-color: #3b82f6;
            color: #fff;
            font-weight: 500;
            padding: 11px;
            border-radius: 8px;
            transition: all 0.2s ease;
        }
        .btn-blue:hover {
            background-color: #2563eb;
            border-color: #2563eb;
            color: #fff;
        }
        .form-control {
            border-radius: 8px;
            padding: 10px 14px;
            border: 1px solid #e2e8f0;
        }
        .form-control:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 4px rgba(59, 130, 246, 0.15);
        }
        .text-blue {
            color: #3b82f6;
            text-decoration: none;
        }
        .text-blue:hover {
            color: #2563eb;
            text-decoration: underline;
        }
        .password-wrapper {
            position: relative;
        }
        .password-toggle {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
            color: #94a3b8;
        }
        .active-session-notice {
            padding: 12px 14px;
            border: 1px solid #cfe0fb;
            border-radius: 10px;
            background: #f5f8ff;
        }
        .active-session-notice-heading {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            color: #1e3a8a;
        }
        .active-session-notice-icon {
            display: grid;
            width: 30px;
            height: 30px;
            flex: 0 0 30px;
            place-items: center;
            border-radius: 8px;
            color: #2563eb;
            background: #e3edff;
        }
        .active-session-notice-heading strong { display: block; font-size: .88rem; }
        .active-session-notice-heading p { margin-top: 3px; color: #536783; font-size: .78rem; line-height: 1.45; }
    </style>
<link rel="stylesheet" href="{{ asset('app-alert.css') }}"><script src="{{ asset('js/app-alert.js') }}"></script>
</head>
<body>

    <!-- Main Card Content Container -->
    {{ $slot }}

    <!-- Bootstrap JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function togglePassword() {
            const passwordInput = document.getElementById('password');
            const toggleIcon = document.getElementById('toggleIcon');
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                toggleIcon.classList.remove('fa-eye-slash');
                toggleIcon.classList.add('fa-eye');
            } else {
                passwordInput.type = 'password';
                toggleIcon.classList.remove('fa-eye');
                toggleIcon.classList.add('fa-eye-slash');
            }
        }
    </script>
@include('layouts.popup-messages')
</body>
</html>