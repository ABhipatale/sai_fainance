<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // a one-time link the customer opens and chooses to share (or refuse) their current location
        Schema::create('location_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained();
            $t->char('token_hash', 64)->unique();             // sha256 of the link token – the token itself is never stored
            $t->foreignId('requested_by')->constrained('users');
            $t->timestamp('expires_at');
            $t->string('status', 10)->default('pending');     // pending | shared | declined
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->unsignedInteger('accuracy')->nullable();      // metres
            $t->timestamp('responded_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'id']);
        });

        // recovery staff: location is recorded only between "start duty" and "end duty"
        Schema::create('duty_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->timestamp('started_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'ended_at']);
        });

        Schema::create('staff_locations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('duty_session_id')->constrained()->cascadeOnDelete();
            $t->decimal('lat', 10, 7);
            $t->decimal('lng', 10, 7);
            $t->unsignedInteger('accuracy')->nullable();
            $t->timestamp('recorded_at')->index();
            $t->timestamps();
            $t->index(['user_id', 'id']);
        });

        // where a payment was taken (proof of a real visit)
        Schema::table('payments', function (Blueprint $t) {
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->dropColumn(['lat', 'lng']);
        });
        Schema::dropIfExists('staff_locations');
        Schema::dropIfExists('duty_sessions');
        Schema::dropIfExists('location_requests');
    }
};
