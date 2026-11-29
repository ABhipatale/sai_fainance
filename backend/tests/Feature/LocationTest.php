<?php

namespace Tests\Feature;

use App\Models\LocationRequest;
use App\Models\StaffLocation;
use App\Models\User;
use Illuminate\Support\Carbon;

class LocationTest extends FinanceTestCase
{
    private function link($customer): array
    {
        $res = $this->actingAsToken($this->admin)->postJson("/api/customers/{$customer->id}/location-requests")->assertCreated();
        return [$res->json('data.id'), basename($res->json('data.url'))];
    }

    // ---- customer: consent link ----------------------------------------------------------------------------

    public function test_customer_shares_location_through_a_one_time_link(): void
    {
        $c = $this->customer('Ganesh Shinde');
        [$id, $token] = $this->link($c);
        $this->assertNotSame($token, LocationRequest::find($id)->token_hash, 'only a hash of the token is stored');

        $this->app['auth']->forgetGuards();
        $this->withToken('')->getJson("/api/public/location/$token")->assertOk()
            ->assertJsonPath('data.first_name', 'Ganesh')->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.mobile');
        $this->postJson("/api/public/location/$token", ['lat' => 18.15, 'lng' => 74.58, 'accuracy' => 12.4])->assertOk();
        $this->postJson("/api/public/location/$token", ['lat' => 1, 'lng' => 1])->assertStatus(422);    // one time only

        $row = $this->actingAsToken($this->admin)->getJson("/api/customers/{$c->id}/location-requests")->assertOk()->json('data.0');
        $this->assertSame(['shared', 18.15, 74.58, 12], [$row['status'], $row['lat'], $row['lng'], $row['accuracy']]);

        $this->actingAsToken($this->admin)->postJson("/api/location-requests/$id/apply")->assertOk();
        $this->assertEquals(18.15, (float) $c->address()->first()->lat);
    }

    public function test_customer_can_refuse_and_links_expire(): void
    {
        $c = $this->customer();
        [, $t1] = $this->link($c);
        $this->postJson("/api/public/location/$t1", ['decline' => true])->assertOk();
        $this->assertSame('declined', LocationRequest::latest('id')->first()->status);
        $this->assertNull(LocationRequest::latest('id')->first()->lat);

        [$id2, $t2] = $this->link($c);
        Carbon::setTestNow(now()->addHours(25));
        $this->getJson("/api/public/location/$t2")->assertJsonPath('data.status', 'expired');
        $this->postJson("/api/public/location/$t2", ['lat' => 18, 'lng' => 74])->assertStatus(422);
        $this->actingAsToken($this->admin)->postJson("/api/location-requests/$id2/apply")->assertStatus(422);
        $this->getJson('/api/public/location/' . str_repeat('x', 48))->assertNotFound();
    }

    public function test_only_people_who_may_edit_the_customer_can_ask(): void
    {
        $c = $this->customer();
        $this->actingAsToken($this->recovery)->postJson("/api/customers/{$c->id}/location-requests")->assertForbidden();
        $other = $this->customer('Other', false);
        $other2 = User::create(['name' => 'M2', 'username' => 'm2', 'password' => 'password1', 'role' => 'manager']);
        \App\Models\RecoveryAssignment::create(['customer_id' => $other->id, 'recovery_user_id' => User::create(['name' => 'R9', 'username' => 'r9', 'password' => 'password1', 'role' => 'recovery', 'manager_id' => $other2->id])->id]);
        $this->actingAsToken($this->manager)->postJson("/api/customers/{$other->id}/location-requests")->assertForbidden();
    }

    // ---- staff: duty tracking --------------------------------------------------------------------------------

    public function test_location_is_recorded_only_while_on_duty(): void
    {
        $api = fn () => $this->actingAsToken($this->recovery);
        $api()->postJson('/api/duty/ping', ['lat' => 18.1, 'lng' => 74.5])->assertStatus(422);       // not on duty → nothing stored
        $this->assertSame(0, StaffLocation::count());

        $api()->postJson('/api/duty/start', ['lat' => 18.1, 'lng' => 74.5])->assertOk();
        $api()->postJson('/api/duty/ping', ['lat' => 18.2, 'lng' => 74.6])->assertOk()->assertJsonPath('data.saved', false); // too soon
        Carbon::setTestNow(now()->addMinute());
        $api()->postJson('/api/duty/ping', ['lat' => 18.2, 'lng' => 74.6])->assertOk()->assertJsonPath('data.saved', true);
        $api()->postJson('/api/duty/stop')->assertOk();
        Carbon::setTestNow(now()->addMinute());
        $api()->postJson('/api/duty/ping', ['lat' => 18.3, 'lng' => 74.7])->assertStatus(422);
        $this->assertSame(2, StaffLocation::count());
        $api()->getJson('/api/duty')->assertJsonPath('data.on_duty', false);
    }

    public function test_admin_sees_live_positions_and_a_days_route_with_payment_spots(): void
    {
        $loan = $this->loan($this->customer('Anita'));
        $this->actingAsToken($this->recovery)->postJson('/api/duty/start', ['lat' => 18.10, 'lng' => 74.50]);
        $this->actingAsToken($this->recovery)->postJson('/api/payments', [
            'loan_account_id' => $loan->id, 'amount' => 1000, 'payment_type' => 'cash', 'cash_location_id' => $this->recCash->id, 'lat' => 18.11, 'lng' => 74.51,
        ])->assertCreated();

        $live = collect($this->actingAsToken($this->admin)->getJson('/api/staff-locations/live')->assertOk()->json('data'))->firstWhere('id', $this->recovery->id);
        $this->assertTrue($live['on_duty']);
        $this->assertSame([18.1, 74.5], [$live['last']['lat'], $live['last']['lng']]);
        $this->assertSame([1, '1000.00'], [$live['today_count'], $live['today_amount']]);

        $trail = $this->actingAsToken($this->manager)->getJson("/api/staff-locations/{$this->recovery->id}/trail")->assertOk()->json('data');
        $this->assertCount(1, $trail['points']);
        $this->assertSame(['Anita', 18.11, 74.51], [$trail['payments'][0]['customer'], $trail['payments'][0]['lat'], $trail['payments'][0]['lng']]);
    }

    public function test_staff_cannot_see_others_and_managers_only_their_own_team(): void
    {
        $this->actingAsToken($this->recovery)->getJson('/api/staff-locations/live')->assertForbidden();
        $this->actingAsToken($this->recovery)->getJson("/api/staff-locations/{$this->recovery->id}/trail")->assertForbidden();

        $m2 = User::create(['name' => 'M2', 'username' => 'm2', 'password' => 'password1', 'role' => 'manager']);
        $this->actingAsToken($m2)->getJson("/api/staff-locations/{$this->recovery->id}/trail")->assertForbidden();
        $this->assertCount(0, $this->actingAsToken($m2)->getJson('/api/staff-locations/live')->json('data'));
    }

    public function test_old_points_are_deleted(): void
    {
        $this->actingAsToken($this->recovery)->postJson('/api/duty/start', ['lat' => 18.1, 'lng' => 74.5]);
        Carbon::setTestNow(now()->addDays(91));
        $this->artisan('finance:prune-locations')->assertSuccessful();
        $this->assertSame(0, StaffLocation::count());
    }
}
