<?php

namespace Tests\Feature\Academic;

use App\Http\Controllers\Api\ModuleStateController;
use App\Http\Middleware\ShieldedFeatureMiddleware;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\Support\AcademicTestCase;

/** T122 / FR-074: feature 003 is not a closed module; the closed grading/exams modules stay closed next to it. */
class ModuleCoexistenceTest extends AcademicTestCase
{
    /** @return list<LaravelRoute> */
    private function academicRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/v1/academic/'),
        ));
    }

    public function test_closed_modules_list_is_unchanged(): void
    {
        $this->assertSame(['study_and_exams', 'grading', 'transcripts', 'batch_print'], ModuleStateController::CLOSED_MODULES);
    }

    public function test_authorized_user_reads_academic_while_closed_modules_stay_locked(): void
    {
        $gm = $this->superAdmin();
        $this->actingAs($gm);

        $this->getJson('/api/v1/academic/years')->assertOk();
        $this->getJson('/api/v1/academic/subjects')->assertOk();
        $this->getJson('/api/v1/academic/rule-sets')->assertOk();
        $this->getJson('/api/v1/academic/enrollments')->assertOk();

        $this->getJson('/api/v1/grades/sheet')->assertStatus(423);
        $this->getJson('/api/v1/exams/pending-batches')->assertStatus(423);
    }

    public function test_no_academic_route_carries_module_closed_or_shielded_middleware(): void
    {
        $routes = $this->academicRoutes();
        $this->assertNotEmpty($routes, 'the academic route group is registered');

        foreach ($routes as $route) {
            $label = implode('|', $route->methods()) . ' ' . $route->uri();
            foreach ($route->gatherMiddleware() as $middleware) {
                $name = is_string($middleware) ? $middleware : 'closure';
                $this->assertStringStartsNotWith('module.closed', $name, "{$label} must not be behind module.closed");
                $this->assertNotSame(ShieldedFeatureMiddleware::class, $name, "{$label} must not be shielded");
            }
        }
    }
}
