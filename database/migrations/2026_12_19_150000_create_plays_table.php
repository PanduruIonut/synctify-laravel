<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per stream, imported from Spotify's streaming-history export
        // (Spotify's API has no listening history beyond the last 50 plays).
        Schema::create('plays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('played_at');                  // when the stream ended, UTC
            $table->unsignedSmallInteger('year');           // local year of played_at
            $table->unsignedInteger('ms_played');
            $table->string('artist_name');
            $table->string('track_name')->default('');
            $table->string('album_name')->default('');
            $table->string('spotify_track_uri', 64)->default('');
            $table->string('source', 10);                   // extended | account
            // Exports are cumulative: importing a newer one must not count twice.
            $table->unique(['user_id', 'played_at', 'spotify_track_uri', 'ms_played'], 'plays_dedupe');
            $table->index(['user_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plays');
    }
};
