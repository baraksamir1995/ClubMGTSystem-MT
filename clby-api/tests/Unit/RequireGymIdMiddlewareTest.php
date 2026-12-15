<?php

namespace Tests\Unit;

use App\Http\Middleware\RequireGymId;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RequireGymIdMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The middleware also enforces gym suspension, read from gyms.
        Schema::create('gyms', function ($t) { $t->uuid('id')->primary(); $t->string('name')->nullable(); });
        (require database_path('migrations/2026_12_15_170203_add_access_controls_to_gyms.php'))->up();
    }

    public function test_blocks_user_of_a_suspended_gym()
    {
        DB::table('gyms')->insert(['id' => 'suspended-gym', 'name' => 'X', 'operational_status' => 'suspended']);

        $user = new \stdClass();
        $user->gym_id = 'suspended-gym';
        $user->role = 'member';

        $request = Request::create('/test', 'GET');
        $request->setUserResolver(fn () => $user);

        $response = (new RequireGymId())->handle($request, fn () => new JsonResponse(['ok' => true]));

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertEquals('GYM_SUSPENDED', $response->getData(true)['code']);
    }

    public function test_blocks_user_without_gym_id()
    {
        $middleware = new RequireGymId();

        $user = new \stdClass();
        $user->gym_id = null;

        $request = Request::create('/test', 'GET');
        $request->setUserResolver(fn () => $user);

        $response = $middleware->handle($request, fn () => new JsonResponse(['ok' => true]));

        $this->assertEquals(403, $response->getStatusCode());
    }

    public function test_allows_user_with_gym_id()
    {
        $middleware = new RequireGymId();

        $user = new \stdClass();
        $user->gym_id = 'some-gym-id';

        $request = Request::create('/test', 'GET');
        $request->setUserResolver(fn () => $user);

        $response = $middleware->handle($request, fn () => new JsonResponse(['ok' => true]));

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_blocks_null_user()
    {
        $middleware = new RequireGymId();

        $request = Request::create('/test', 'GET');
        $request->setUserResolver(fn () => null);

        $response = $middleware->handle($request, fn () => new JsonResponse(['ok' => true]));

        $this->assertEquals(403, $response->getStatusCode());
    }
}
