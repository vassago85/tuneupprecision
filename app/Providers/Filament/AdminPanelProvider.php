<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\KpiStatsWidget;
use App\Filament\Widgets\LowStockProductsWidget;
use App\Filament\Widgets\NeedsActionWidget;
use App\Filament\Widgets\PayoutsWidget;
use App\Filament\Widgets\RecentActivityWidget;
use App\Filament\Widgets\UpcomingTrainingWidget;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName('Tune Up')
            ->favicon(asset('favicon.svg'))
            ->colors([
                // Precision Copper reserved for primary actions & high-value emphasis.
                'primary' => Color::hex('#D45B2E'),
                // True neutral ramp — kills the pervasive pale-blue tint the old
                // charcoal (slate-navy) gray caused across surfaces.
                'gray' => Color::Zinc,
                'info' => Color::hex('#2A78D6'),
                'success' => Color::hex('#1BAF7A'),
                'warning' => Color::hex('#B5790B'),
                'danger' => Color::hex('#C9433F'),
            ])
            // Compact SaaS shell: narrower sidebar, capped content width.
            ->sidebarWidth('14rem')
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::SevenExtraLarge)
            ->navigationGroups([
                'Training',
                'Commerce',
                'Rifle Builder',
                'System',
            ])
            // Inject the design-system stylesheet (semantic tokens + component
            // overrides). Inlined so it always loads with no Vite/asset-URL step.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => file_exists($path = public_path('css/admin-theme.css'))
                    ? '<style>'.file_get_contents($path).'</style>'
                    : '',
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            // Sidebar link to the public rifle-builder preview. It lives on
            // the site (Livewire), not inside Filament, so this is a plain URL
            // link — the /rifle-builder route is gated so only Dirk sees it.
            ->navigationItems([
                NavigationItem::make('rifle-builder-preview')
                    ->label('Rifle Builder (preview)')
                    ->icon(Heroicon::OutlinedEye)
                    ->group('Rifle Builder')
                    ->sort(1)
                    ->url(fn (): string => route('rifle-builder'), shouldOpenInNewTab: true),
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                NeedsActionWidget::class,       // sort 0 · full
                KpiStatsWidget::class,          // sort 1 · full · 4 KPI tiles
                PayoutsWidget::class,           // sort 2 · full · 4 payout tiles
                UpcomingTrainingWidget::class,  // sort 3 · 2/3
                RecentActivityWidget::class,    // sort 4 · 1/3  (packs with UpcomingTraining)
                LowStockProductsWidget::class,  // sort 5 · full (conditional)
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
