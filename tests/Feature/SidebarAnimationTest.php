<?php

namespace Tests\Feature;

use Tests\TestCase;

class SidebarAnimationTest extends TestCase
{
    public function test_store_hub_dropdown_keeps_bootstrap_collapse_animation_available(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString(
            '#appSidebar #storeHubDropdown.collapsing { display: block !important;',
            $css
        );
        $this->assertStringContainsString('transition: height 220ms ease;', $css);
        $this->assertStringContainsString(
            '#appSidebar:not(:hover):not(:focus-within) #storeHubDropdown',
            $css
        );
        $this->assertStringNotContainsString(
            '#storeHubDropdown.show { display: block !important; height: auto !important;',
            $css
        );
    }

    public function test_collapsed_sidebar_uses_small_dots_for_all_notification_indicators(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $sidebar = file_get_contents(resource_path('views/layouts/sidebar.blade.php'));

        $this->assertStringContainsString(
            '#appSidebar:not(:hover):not(:focus-within) .sidebar-notification-indicator:not(.d-none)',
            $css
        );
        $this->assertStringContainsString('width: 8px !important;', $css);
        $this->assertStringContainsString('font-size: 0 !important;', $css);
        $this->assertSame(4, substr_count($sidebar, 'sidebar-notification-indicator'));
        $this->assertStringContainsString(
            'sidebar-notification-indicator badge rounded-pill bg-danger ms-auto',
            $sidebar
        );
    }

    public function test_mobile_sidebar_keeps_the_account_footer_pinned_and_readable(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $sidebar = file_get_contents(resource_path('views/layouts/sidebar.blade.php'));

        $this->assertStringContainsString('sidebar-account pt-3 border-top', $sidebar);
        $this->assertStringContainsString('sidebar-logout-label', $sidebar);
        $this->assertStringContainsString('#appSidebar .sidebar-account { flex: 0 0 auto;', $css);
        $this->assertStringContainsString('bottom: 0; height: auto !important; max-height: 100%;', $css);
        $this->assertStringContainsString('#appSidebar .sidebar-account #sidebarClock { display: none !important; }', $css);
        $this->assertStringContainsString('#appSidebar .sidebar-logout-label { display: inline;', $css);
        $this->assertStringNotContainsString('margin-bottom: calc(-1rem - env(safe-area-inset-bottom))', $css);
        $this->assertStringContainsString('.pagination-summary { flex-direction: column;', $css);
    }

    public function test_mobile_pagination_uses_compact_previous_page_and_next_controls(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));
        $pagination = file_get_contents(resource_path('views/vendor/pagination/bootstrap-5.blade.php'));

        $this->assertStringContainsString('pagination-desktop d-none d-md-flex', $pagination);
        $this->assertStringContainsString('pagination-mobile d-flex d-md-none', $pagination);
        $this->assertStringContainsString('pagination-mobile-status', $pagination);
        $this->assertStringContainsString("{{ __('Page') }} {{ \$paginator->currentPage() }}", $pagination);
        $this->assertStringContainsString('.pagination-mobile { justify-content: center; }', $css);
    }
}
