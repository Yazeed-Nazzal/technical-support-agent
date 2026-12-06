<?php

namespace App\Providers;

use App\Ai\Agents\TechnicalSupportAgent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Gate::define('use-evaluation-playground', static fn (User $user): bool => app()->environment(['local', 'testing']) && $user->role === 'admin');

        Event::listen(
            [StartingStep::class, StepCompleted::class, InvokingTool::class, ToolInvoked::class, ToolFailed::class],
            static function (StartingStep|StepCompleted|InvokingTool|ToolInvoked|ToolFailed $event): void {
                if ($event->agent instanceof TechnicalSupportAgent) {
                    $event->agent->executionTrace?->observe($event);
                }
            },
        );
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
