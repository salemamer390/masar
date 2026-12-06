<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment module: open jobs, candidates moving through hiring stages,
 * interviews, and an optional Google Sheet source per company.
 *
 * Only new tables are created. Nothing existing is altered. Every table
 * carries company_id so one company never sees another company's candidates.
 * Re-running is safe: each table is created only when it does not exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('recruitment_jobs')) {
            Schema::create('recruitment_jobs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('title', 150);
                $table->unsignedBigInteger('department_id')->nullable()->index();
                $table->unsignedSmallInteger('openings')->default(1);
                // open | closed
                $table->string('status', 20)->default('open');
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'status']);
            });
        }

        if (! Schema::hasTable('recruitment_candidates')) {
            Schema::create('recruitment_candidates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('recruitment_job_id')->nullable()->index();
                $table->string('full_name', 190);
                $table->string('phone', 50)->nullable();
                $table->string('phone_key', 30)->nullable();
                $table->string('email', 190)->nullable();
                // applied | screening | interview | offer | hired | rejected
                $table->string('stage', 20)->default('applied');
                // manual | excel | sheet
                $table->string('source', 20)->default('manual');
                $table->string('cv_path', 500)->nullable();
                $table->string('cv_name', 255)->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('employee_id')->nullable()->index();
                $table->timestamp('hired_at')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'stage']);
                $table->index(['company_id', 'phone_key']);
                $table->index(['company_id', 'email']);
            });
        }

        if (! Schema::hasTable('recruitment_interviews')) {
            Schema::create('recruitment_interviews', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('candidate_id')->index();
                $table->dateTime('scheduled_at');
                $table->string('interviewer', 150)->nullable();
                // in_person | online
                $table->string('mode', 20)->default('in_person');
                // scheduled | done | cancelled
                $table->string('status', 20)->default('scheduled');
                $table->unsignedTinyInteger('rating')->nullable();
                $table->text('note')->nullable();
                $table->timestamps();
                $table->index(['company_id', 'scheduled_at']);
            });
        }

        if (! Schema::hasTable('recruitment_sheet_sources')) {
            Schema::create('recruitment_sheet_sources', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();
                $table->string('url', 1000);
                $table->timestamp('last_synced_at')->nullable();
                $table->string('last_result', 500)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_sheet_sources');
        Schema::dropIfExists('recruitment_interviews');
        Schema::dropIfExists('recruitment_candidates');
        Schema::dropIfExists('recruitment_jobs');
    }
};
