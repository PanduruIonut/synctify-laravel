<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Listening history from Spotify's "Download your data" exports: the
// extended streaming history (whole account) or the account data package
// (last year). The browser unpacks the zip and posts the plays in batches.
class ListeningController extends Controller
{
    // Spotify counts a play as a stream from 30 seconds.
    private const STREAM_MS = 30000;
    // Years are split at local midnight, not UTC.
    private const TIMEZONE = 'Europe/Bucharest';
    private const MAX_BATCH = 5000;
    private const TOP_ARTISTS = 10;

    public function import(Request $request, $spotify_id)
    {
        $user = User::where('spotify_id', $spotify_id)->first();
        if (!$user) {
            return response()->json(['error' => 'User not found'], 404);
        }

        $source = $request->input('source');
        $plays = $request->input('plays');
        if (!in_array($source, ['extended', 'account'], true) || !is_array($plays) || count($plays) > self::MAX_BATCH) {
            return response()->json(['error' => 'Expected source (extended|account) and up to ' . self::MAX_BATCH . ' plays'], 422);
        }

        if ($source === 'extended') {
            // The extended history also covers the year the account-data
            // package holds; drop that copy so it is not counted twice.
            DB::table('plays')->where('user_id', $user->id)->where('source', 'account')->delete();
        }

        $rows = [];
        $skipped = 0;
        foreach ($plays as $p) {
            $artist = trim((string) ($p['artist'] ?? ''));
            $ms = $p['ms'] ?? null;
            $ts = $p['ts'] ?? null;
            if ($artist === '' || !is_numeric($ms) || !is_string($ts) || $ts === '') {
                $skipped++;
                continue;
            }
            try {
                $at = Carbon::parse($ts, 'UTC')->utc();
            } catch (\Throwable $e) {
                $skipped++;
                continue;
            }
            $rows[] = [
                'user_id' => $user->id,
                'played_at' => $at->format('Y-m-d H:i:s'),
                'year' => $at->copy()->setTimezone(self::TIMEZONE)->year,
                'ms_played' => max(0, (int) $ms),
                'artist_name' => mb_substr($artist, 0, 255),
                'track_name' => mb_substr((string) ($p['track'] ?? ''), 0, 255),
                'album_name' => mb_substr((string) ($p['album'] ?? ''), 0, 255),
                'spotify_track_uri' => mb_substr((string) ($p['uri'] ?? ''), 0, 64),
                'source' => $source,
            ];
        }

        $imported = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $imported += DB::table('plays')->insertOrIgnore($chunk);
        }

        return response()->json([
            'received' => count($plays),
            'imported' => $imported,
            'duplicates' => count($rows) - $imported,
            'skipped' => $skipped,
        ]);
    }

    public function years($spotify_id)
    {
        $user = User::where('spotify_id', $spotify_id)->first();
        if (!$user) {
            return response()->json(['error' => 'User not found'], 404);
        }

        $range = DB::table('plays')->where('user_id', $user->id)
            ->selectRaw('COUNT(*) n, MIN(played_at) first_play, MAX(played_at) last_play, MAX(source) source')
            ->first();

        $totals = DB::table('plays')->where('user_id', $user->id)
            ->selectRaw('year, SUM(ms_played) ms, SUM(ms_played >= ?) streams, COUNT(DISTINCT artist_name) artists', [self::STREAM_MS])
            ->groupBy('year')->orderByDesc('year')->get();

        // Top artists per year by time listened.
        $top = DB::select('
            SELECT year, artist_name, ms, streams FROM (
                SELECT year, artist_name, SUM(ms_played) ms, SUM(ms_played >= ?) streams,
                       ROW_NUMBER() OVER (PARTITION BY year ORDER BY SUM(ms_played) DESC) rn
                FROM plays WHERE user_id = ? GROUP BY year, artist_name
            ) t WHERE rn <= ? ORDER BY year DESC, rn', [self::STREAM_MS, $user->id, self::TOP_ARTISTS]);

        // Each of those artists' most played track that year (its URI also
        // lets the browser look up the artist's picture).
        $tracks = [];
        foreach (DB::select('
            SELECT t.year, t.artist_name, t.track_name, t.uri FROM (
                SELECT p.year, p.artist_name, p.track_name, MAX(p.spotify_track_uri) uri,
                       ROW_NUMBER() OVER (PARTITION BY p.year, p.artist_name ORDER BY SUM(p.ms_played) DESC) rn
                FROM plays p
                JOIN (
                    SELECT year, artist_name FROM (
                        SELECT year, artist_name,
                               ROW_NUMBER() OVER (PARTITION BY year ORDER BY SUM(ms_played) DESC) rn
                        FROM plays WHERE user_id = ? GROUP BY year, artist_name
                    ) a WHERE rn <= ?
                ) top ON top.year = p.year AND top.artist_name = p.artist_name
                WHERE p.user_id = ?
                GROUP BY p.year, p.artist_name, p.track_name
            ) t WHERE t.rn = 1', [$user->id, self::TOP_ARTISTS, $user->id]) as $t) {
            $tracks[$t->year . '|' . $t->artist_name] = $t;
        }

        $years = [];
        foreach ($totals as $y) {
            $years[$y->year] = [
                'year' => (int) $y->year,
                'ms' => (int) $y->ms,
                'streams' => (int) $y->streams,
                'artists' => (int) $y->artists,
                'top_artists' => [],
            ];
        }
        foreach ($top as $a) {
            $track = $tracks[$a->year . '|' . $a->artist_name] ?? null;
            $years[$a->year]['top_artists'][] = [
                'name' => $a->artist_name,
                'ms' => (int) $a->ms,
                'streams' => (int) $a->streams,
                'top_track' => $track?->track_name ?: null,
                'track_uri' => $track?->uri ?: null,
            ];
        }

        return response()->json([
            'plays' => (int) $range->n,
            'first_play' => $range->first_play,
            'last_play' => $range->last_play,
            'source' => $range->source,
            'years' => array_values($years),
        ]);
    }
}
