<?php

namespace Tests\Feature;

use App\Models\{Company, CompanyMembership, Factory, Order, Permission, Role, User};
use App\Support\{CompanyContext, MembershipAssignments};
use Database\Seeders\{FactorySeeder, RoleTableSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A laser operator who also bends holds both positions, and one of them is
 * active at a time. The position select in the page header sends the active
 * one as X-Assignment-ID, so every check on the server follows it.
 */
class ActivePositionSwitchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $manager;
    private User $customer;
    private Factory $sheets;
    private Factory $bending;
    private bool $nativeSchema = false;

    protected function beforeRefreshingDatabase(): void
    {
        $this->nativeSchema = \Illuminate\Database\Schema\Builder::$alwaysUsesNativeSchemaOperationsIfPossible;
        if (DB::getDriverName() === 'mysql') Schema::useNativeSchemaOperationsIfPossible();
    }
    protected function afterRefreshingDatabase(): void { Schema::useNativeSchemaOperationsIfPossible($this->nativeSchema); }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleTableSeeder::class);
        $this->company = Company::where('slug', 'metalworks')->firstOrFail();
        $this->in(fn () => (new FactorySeeder)->run());
        $this->sheets = $this->in(fn () => Factory::activeWorkshops()->where('value', 'DXF')->firstOrFail());
        $this->bending = $this->in(fn () => Factory::activeWorkshops()->where('value', 'DLD')->firstOrFail());
        $this->manager = $this->account('manager@example.invalid', 'manager');
        $this->customer = $this->account('customer@example.invalid', 'authenticatedUser');
    }

    public function test_an_extra_org_chart_position_can_be_chosen_and_moves_the_role_and_workshop(): void
    {
        $operator = $this->laserOperatorWhoAlsoBends();
        $this->as($operator);

        // Signing in opens the first position, and both positions are offered.
        $me = $this->getJson('/api/user', $this->headers())->assertOk()
            ->assertJsonPath('role.name', 'laser')
            ->assertJsonPath('factory.id', $this->sheets->id)
            ->assertJsonCount(2, 'assignments');
        $laser = collect($me->json('assignments'))->firstWhere('role.name', 'laser');
        $bend = collect($me->json('assignments'))->firstWhere('role.name', 'bend');
        $this->assertSame($laser['id'], $me->json('assignment_id'));
        $this->assertTrue($laser['is_primary']);
        $this->assertSame(['Լազերի օպերատոր', 'Կռման օպերատոր'], [$laser['position']['name'], $bend['position']['name']]);
        $this->assertSame($this->bending->id, $bend['factory']['id']);

        // Choosing the bend position makes it the role and workshop of the request.
        $this->getJson('/api/user', $this->headers($bend['id']))->assertOk()
            ->assertHeader('X-Assignment-ID', (string) $bend['id'])
            ->assertJsonPath('role.name', 'bend')
            ->assertJsonPath('factory.id', $this->bending->id)
            ->assertJsonPath('assignment_id', $bend['id'])
            ->assertJsonCount(2, 'assignments');

        // Each position sees its own workshop only.
        foreach ([[$laser, $this->sheets, $this->bending], [$bend, $this->bending, $this->sheets]] as [$row, $own, $other]) {
            $this->getJson('/api/factories/factory', $this->headers($row['id']))->assertOk()
                ->assertJsonCount(1)->assertJsonPath('0.id', $own->id);
            $this->getJson('/api/factories/factory/'.$own->id, $this->headers($row['id']))->assertOk();
            $this->getJson('/api/factories/factory/'.$other->id, $this->headers($row['id']))->assertForbidden();
        }

        // Without a choice the first position stays the default, as before.
        $this->getJson('/api/user', $this->headers())->assertOk()->assertJsonPath('role.name', 'laser');
    }

    public function test_tasks_and_status_changes_follow_the_active_position(): void
    {
        $operator = $this->laserOperatorWhoAlsoBends();
        $sheetTask = $this->task('Sheet task', $this->sheets, $operator);
        $bendTask = $this->task('Bend task', $this->bending, $operator);
        [$laser, $bend] = $this->rows($operator);
        $this->as($operator);

        foreach ([[$laser, $this->sheets, $sheetTask, $bendTask, $this->bending], [$bend, $this->bending, $bendTask, $sheetTask, $this->sheets]] as [$row, $workshop, $own, $other, $otherWorkshop]) {
            $this->getJson('/api/factories/factory/'.$workshop->id, $this->headers($row->id))->assertOk()
                ->assertSee($own->name)->assertDontSee($other->name);
            $this->putJson('/api/factories/updateOrder/'.$other->id, ['factory_id' => $otherWorkshop->id, 'factory_order' => ['status' => 'pending']], $this->headers($row->id))
                ->assertForbidden();
        }
    }

    public function test_positions_the_employee_does_not_hold_are_refused(): void
    {
        $operator = $this->laserOperatorWhoAlsoBends();
        $colleague = $this->account('colleague@example.invalid', 'laser');
        $foreign = $this->membership($colleague)->assignments()->firstOrFail();
        [$laser, $bend] = $this->rows($operator);
        $this->as($operator);
        $this->getJson('/api/user', $this->headers($foreign->id))->assertForbidden()->assertJsonPath('message', 'Position access denied.');

        // A position taken away is refused too; the remaining one still opens.
        $this->in(fn () => MembershipAssignments::sync($this->membership($operator), [['role_id' => $laser->role_id, 'factory_id' => $laser->factory_id]]));
        $this->as($operator);
        $this->getJson('/api/user', $this->headers($bend->id))->assertForbidden()->assertJsonPath('message', 'Position access denied.');
        $this->getJson('/api/user', $this->headers())->assertOk()->assertJsonPath('assignment_id', $laser->id)->assertJsonCount(1, 'assignments');
    }

    public function test_an_employee_with_one_position_works_as_before(): void
    {
        $operator = $this->account('single@example.invalid', 'laser', $this->sheets->id);
        $own = $this->membership($operator)->assignments()->firstOrFail();
        $this->as($operator);
        $this->getJson('/api/user', $this->headers())->assertOk()
            ->assertJsonPath('role.name', 'laser')
            ->assertJsonPath('factory.id', $this->sheets->id)
            ->assertJsonCount(1, 'assignments')
            ->assertJsonPath('assignment_id', $own->id);
        $this->getJson('/api/user', $this->headers($own->id))->assertOk()->assertJsonPath('role.name', 'laser');
    }

    /** The manager places a laser operator in the bend position as an extra one, in the org chart. */
    private function laserOperatorWhoAlsoBends(): User
    {
        $operator = $this->account('operator@example.invalid', 'laser', $this->sheets->id);
        $this->membership($operator)->permissions()->sync(Permission::whereIn('slug', ['factory.view', 'factory.order_update', 'factory.download'])->pluck('id')->mapWithKeys(fn ($id) => [$id => ['allowed' => true]])->all());
        $this->as($this->manager);
        $laser = $this->chartPosition('Լազերի օպերատոր', 'laser', $this->sheets->id);
        $bend = $this->chartPosition('Կռման օպերատոր', 'bend', $this->bending->id);
        $unplaced = collect($this->getJson('/api/org-chart', $this->headers())->assertOk()->json('unplaced'))->firstWhere('user_id', $operator->id);
        $this->postJson("/api/org-chart/positions/$laser/members", ['user_id' => $operator->id, 'replace_assignment_id' => $unplaced['assignment_id']], $this->headers())->assertOk();
        $this->postJson("/api/org-chart/positions/$bend/members", ['user_id' => $operator->id], $this->headers())->assertOk();
        $this->assertCount(2, $this->rows($operator));
        return $operator;
    }

    private function chartPosition(string $name, string $role, int $factoryId): int
    {
        $chart = $this->postJson('/api/org-chart/positions', ['name' => $name, 'role_id' => $this->role($role), 'factory_id' => $factoryId], $this->headers())->assertCreated();
        return (int) collect($chart->json('positions'))->firstWhere('name', $name)['id'];
    }

    private function task(string $name, Factory $workshop, User $operator): Order
    {
        return $this->in(function () use ($name, $workshop, $operator) {
            $order = Order::create(['name' => $name, 'user_id' => $this->customer->id, 'creator_id' => $this->manager->id]);
            $order->factories()->attach($workshop->id, ['operator_id' => $operator->id]);
            return $order;
        });
    }

    private function rows(User $user): array { return $this->membership($user)->assignments()->orderBy('id')->get()->all(); }
    private function in(callable $fn): mixed { return app(CompanyContext::class)->run($this->company, $fn); }
    private function role(string $name): int { return (int) Role::where('name', $name)->value('id'); }
    private function account(string $email, string $role, ?int $factoryId = null): User
    {
        return $this->in(fn () => User::create(['name' => 'Test Person', 'email' => $email, 'password' => 'test-password', 'role_id' => $this->role($role), 'factory_id' => $factoryId]));
    }
    private function membership(User $user): CompanyMembership { return CompanyMembership::where('user_id', $user->id)->where('company_id', $this->company->id)->firstOrFail(); }
    private function headers(mixed $assignmentId = null): array { return ['X-Company-ID' => $this->company->id, ...($assignmentId !== null ? ['X-Assignment-ID' => (string) $assignmentId] : [])]; }
    private function as(User $user): void { app(CompanyContext::class)->set(null); $user->unsetRelation('role')->unsetRelation('factory'); Sanctum::actingAs($user); }
}
