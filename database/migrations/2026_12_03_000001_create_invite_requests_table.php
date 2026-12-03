<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "اطلب دعوة الآن" requests from the signup page.
 *
 * A visitor without an invite code leaves a name, the email the code should go
 * to and a phone number. The owner reads the requests in the /owner "الدعوات"
 * tab, creates a code for that email and marks the request done. Nothing here
 * creates an account or a code by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invite_requests')) {
            return;
        }

        Schema::create('invite_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('email', 190)->index();
            $table->string('phone', 50);
            // new: waiting for the owner | invited: a code was created | closed: no action.
            $table->string('status', 20)->default('new');
            $table->unsignedBigInteger('invite_id')->nullable()->index();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invite_requests');
    }
};
