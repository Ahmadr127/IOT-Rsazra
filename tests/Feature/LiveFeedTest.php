<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LiveFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Live page updates are polled from GET /live (no Reverb / extra port).
class LiveFeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_poll_returns_only_the_position(): void
    {
        LiveFeed::push('dev-a', 'status');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->getJson(route('live'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJson(['seq' => (int) DB::table('live_updates')->max('id'), 'messages' => [], 'resync' => false]);
    }

    public function test_later_poll_returns_changes_with_only_the_newest_reading_per_device(): void
    {
        $start = LiveFeed::since(null)['seq'];
        LiveFeed::push('dev-a', 'reading', ['ch_s1' => 20.0]);
        LiveFeed::push('dev-b', 'reading', ['ch_s1' => 5.0]);
        LiveFeed::push('dev-a', 'event');
        LiveFeed::push('dev-a', 'reading', ['ch_s1' => 21.5]);
        LiveFeed::notifyLobby('event');

        $answer = $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->getJson(route('live', ['after' => $start]))
            ->assertOk()
            ->json();

        $this->assertFalse($answer['resync']);
        $this->assertSame((int) DB::table('live_updates')->max('id'), $answer['seq']);
        $this->assertSame([
            ['dev-b', 'reading'], ['dev-a', 'event'], ['dev-a', 'reading'], ['', 'lobby'],
        ], array_map(fn ($m) => [$m['identifier'], $m['kind']], $answer['messages']));
        $this->assertEquals(21.5, $answer['messages'][2]['live']['ch_s1']);

        // Nothing new: empty answer, same position.
        $again = LiveFeed::since($answer['seq']);
        $this->assertSame([], $again['messages']);
        $this->assertSame($answer['seq'], $again['seq']);
    }

    public function test_page_that_fell_behind_is_told_to_resync(): void
    {
        LiveFeed::push('dev-a', 'status');
        $seq = LiveFeed::since(null)['seq'];
        LiveFeed::push('dev-a', 'status');
        LiveFeed::push('dev-a', 'status');
        // Older rows pruned meanwhile, including the page's position.
        DB::table('live_updates')->where('id', '<=', $seq + 1)->delete();

        $this->assertTrue(LiveFeed::since($seq)['resync']);
        // Position ahead of the table (table emptied): resync too.
        $this->assertTrue(LiveFeed::since($seq + 1000)['resync']);
    }

    public function test_old_rows_are_pruned(): void
    {
        DB::table('live_updates')->insert(array_fill(0, 5, ['kind' => 'status', 'identifier' => 'x', 'created_at' => now()]));
        DB::statement("SELECT setval(pg_get_serial_sequence('live_updates', 'id'), ?)", [LiveFeed::KEEP_ROWS + 199]);

        LiveFeed::push('dev-a', 'status'); // id KEEP_ROWS + 200: prune pass

        $this->assertSame(1, DB::table('live_updates')->count());
    }
}
