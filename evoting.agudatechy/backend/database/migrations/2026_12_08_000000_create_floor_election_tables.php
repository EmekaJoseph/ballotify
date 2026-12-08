<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Floor elections (events.mode = 'floor'): posts filled one at a time at the meeting,
 * from 2–3 nominees named on the spot. Normal events never use these tables.
 *
 *   events ─< floor_rounds ─< floor_nominees           (on the ballot; votes = running total)
 *                          ├─< floor_round_voters      (THAT a code voted in the round, never for whom)
 *                          ├─< floor_nominations       (names members put forward; the organiser picks the nominees)
 *                          └─< floor_round_nominators  (THAT a code nominated in the round, never whom)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            // standard = a normal election (every existing event); floor = a floor election.
            $table->string('mode', 10)->default('standard')->after('link_token');
            // Floor elections: show the vote counts while a vote is open (off = once it closes).
            $table->boolean('floor_live_counts')->default(false)->after('mode');
        });

        Schema::create('floor_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // The post, e.g. "Chairman", and its vice, e.g. "Vice Chairman" (null = no vice).
            $table->string('title', 120);
            $table->string('vice_title', 120)->nullable();
            // draft -> voting -> closed -> declared
            $table->string('status', 10)->default('draft');
            // Members can put names forward for this post (from their phones, with their code).
            $table->boolean('nominations_open')->default(false);
            // A follow-up vote between tied nominees of an earlier round.
            $table->foreignId('follow_up_of')->nullable()->constrained('floor_rounds')->nullOnDelete();
            $table->timestamp('voting_opened_at')->nullable();
            // Countdown end (null = no countdown; the organiser closes it).
            $table->timestamp('closes_at')->nullable();
            $table->timestamp('voting_closed_at')->nullable();
            // Ballots cast in this round.
            $table->unsignedInteger('ballots')->default(0);
            $table->unsignedBigInteger('winner_nominee_id')->nullable();
            $table->unsignedBigInteger('vice_nominee_id')->nullable();
            $table->timestamp('declared_at')->nullable();
            $table->timestamps();
            $table->index(['event_id', 'position']);
            $table->index(['event_id', 'status']);
        });

        Schema::create('floor_nominees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_id')->constrained('floor_rounds')->cascadeOnDelete();
            $table->string('name', 120);
            // Lower-case, single-spaced: "Ada Obi" and "ada  obi" are the same person.
            $table->string('normalized_name', 120);
            $table->unsignedInteger('votes')->default(0);
            $table->timestamps();
            $table->unique(['round_id', 'normalized_name']);
        });

        // Names put forward by members. Not linked to who put them forward.
        Schema::create('floor_nominations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_id')->constrained('floor_rounds')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('normalized_name', 120);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['round_id', 'normalized_name']);
        });

        // One nomination per code per post: only THAT the code nominated, never whom.
        Schema::create('floor_round_nominators', function (Blueprint $table) {
            $table->foreignId('round_id')->constrained('floor_rounds')->cascadeOnDelete();
            $table->foreignId('voter_id')->constrained()->cascadeOnDelete();
            $table->primary(['round_id', 'voter_id']);
        });

        // SECRET BALLOT: one row per (round, code) only to stop a second vote in the same
        // round. Nothing here, or anywhere, records which nominee a code chose.
        Schema::create('floor_round_voters', function (Blueprint $table) {
            $table->foreignId('round_id')->constrained('floor_rounds')->cascadeOnDelete();
            $table->foreignId('voter_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['round_id', 'voter_id']);
            $table->index('voter_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('floor_round_nominators');
        Schema::dropIfExists('floor_nominations');
        Schema::dropIfExists('floor_round_voters');
        Schema::dropIfExists('floor_nominees');
        Schema::dropIfExists('floor_rounds');
        // Only the columns that exist: a database migrated before a column was added doesn't have it.
        $columns = array_values(array_filter(['mode', 'floor_live_counts'], fn ($c) => Schema::hasColumn('events', $c)));
        if ($columns) {
            Schema::table('events', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
