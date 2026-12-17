<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Network › Photographers: the directory profile a photographer account fills in (everything declared by the
// photographer; checked_at only set by an admin later), and booking requests sent from the directory. A booking
// request is a message in My space › Messages (message_id: the message that carried it); no payment is taken.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photographer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name', 80);                              // name or studio, as shown in the directory
            $table->string('city', 80);
            $table->char('country', 2);                              // countries code
            $table->json('services');                                // photo_services codes
            $table->unsignedInteger('rate_from')->nullable();        // declared starting price per match
            $table->char('rate_currency', 3)->nullable();            // currencies code (XOF = CFA franc)
            $table->unsignedSmallInteger('delivery_hours')->nullable();
            $table->boolean('listed')->default(false);               // shown in the public directory
            $table->timestamp('pro_requested_at')->nullable();       // asked for Photographer Pro (no payment yet)
            $table->timestamp('checked_at')->nullable();             // an admin checked the profile (later)
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['listed', 'country']);
        });

        Schema::create('photo_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('photographer_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('requester_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('club_id')->nullable()->constrained()->nullOnDelete(); // sent by club staff for the club
            $table->string('service', 20);                           // photo_services code
            $table->date('match_date');
            $table->string('venue', 120);
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['photographer_user_id', 'requester_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_bookings');
        Schema::dropIfExists('photographer_profiles');
    }
};
