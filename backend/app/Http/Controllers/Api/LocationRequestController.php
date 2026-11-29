<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\LocationRequest;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Consent-based customer location: staff send a one-time link; the customer decides whether to share.
 * Nothing is collected unless the customer presses "share" and the phone itself allows it.
 */
class LocationRequestController extends ApiController
{
    public const VALID_HOURS = 24;

    private function row(LocationRequest $l): array
    {
        return [
            'id' => $l->id, 'status' => $l->state(), 'lat' => $l->lat, 'lng' => $l->lng, 'accuracy' => $l->accuracy,
            'requested_by' => $l->requester?->name, 'created_at' => $l->created_at?->toDateTimeString(),
            'expires_at' => $l->expires_at->toDateTimeString(), 'responded_at' => $l->responded_at?->toDateTimeString(),
        ];
    }

    public function index(Customer $customer)
    {
        Gate::authorize('view', $customer);
        return $this->ok(LocationRequest::with('requester:id,name')->where('customer_id', $customer->id)->orderByDesc('id')->limit(20)->get()->map(fn ($l) => $this->row($l)));
    }

    public function store(Request $r, Customer $customer)
    {
        Gate::authorize('update', $customer);
        $token = Str::random(48);
        $l = LocationRequest::create([
            'customer_id' => $customer->id, 'token_hash' => hash('sha256', $token), 'requested_by' => $this->user($r)->id,
            'expires_at' => now()->addHours(self::VALID_HOURS), 'status' => 'pending',
        ]);
        Audit::log('location.requested', $customer, null, ['request_id' => $l->id]);
        // the plain token exists only in this response (it goes into the link sent to the customer)
        return $this->ok($this->row($l->load('requester')) + ['url' => rtrim(config('app.url'), '/') . '/l/' . $token], 'Link created', 201);
    }

    /** Use a shared location as the customer's saved home/shop location. */
    public function apply(LocationRequest $locationRequest)
    {
        $c = Customer::findOrFail($locationRequest->customer_id);
        Gate::authorize('update', $c);
        if ($locationRequest->status !== 'shared') {
            throw ValidationException::withMessages(['location' => ['This request has no shared location.']]);
        }
        $c->address()->updateOrCreate([], ['lat' => $locationRequest->lat, 'lng' => $locationRequest->lng]);
        Audit::log('location.applied', $c, null, ['request_id' => $locationRequest->id]);
        return $this->ok(null, 'Saved as customer location');
    }

    // ---- public (customer's phone, no login) ---------------------------------------------------------------

    private function byToken(string $token): LocationRequest
    {
        $l = LocationRequest::with('customer:id,name')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($l, 404, 'This link is not valid.');
        return $l;
    }

    public function publicShow(string $token)
    {
        $l = $this->byToken($token);
        return $this->ok([
            'finance' => SettingsController::general()['name'] ?? 'Sai Finance',
            'first_name' => Str::of((string) $l->customer?->name)->explode(' ')->first(),
            'status' => $l->state(),
        ]);
    }

    public function publicSubmit(Request $r, string $token)
    {
        $l = $this->byToken($token);
        if ($l->state() !== 'pending') {
            throw ValidationException::withMessages(['link' => ['This link was already used or has expired.']]);
        }
        $d = $r->validate([
            'decline' => 'sometimes|boolean',
            'lat' => 'required_unless:decline,true|nullable|numeric|between:-90,90',
            'lng' => 'required_unless:decline,true|nullable|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0|max:100000',
        ]);
        $declined = $r->boolean('decline');
        $l->update([
            'status' => $declined ? 'declined' : 'shared',
            'lat' => $declined ? null : $d['lat'], 'lng' => $declined ? null : $d['lng'],
            'accuracy' => $declined || !isset($d['accuracy']) ? null : (int) round($d['accuracy']),
            'responded_at' => now(), 'ip' => $r->ip(), 'user_agent' => Str::limit((string) $r->userAgent(), 250, ''),
        ]);
        Audit::log($declined ? 'location.declined' : 'location.shared', $l->customer, null, ['request_id' => $l->id]);
        return $this->ok(['status' => $l->status], $declined ? 'Declined' : 'Thank you');
    }
}
