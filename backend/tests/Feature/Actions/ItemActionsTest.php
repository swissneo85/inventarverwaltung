<?php

namespace Tests\Feature\Actions;

use App\Actions\ActionException;
use App\Actions\Boxes\DeleteBox;
use App\Actions\Items\CreateItem;
use App\Actions\Items\MoveItem;
use App\Actions\Items\SearchItems;
use App\Actions\Items\UpdateItem;
use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use App\Models\User;
use App\Support\IdResolver;
use Tests\TestCase;

/**
 * Die Actions direkt aufgerufen, so wie es später die MCP-Werkzeuge tun.
 */
class ItemActionsTest extends TestCase
{
    public function test_anlegen_ohne_ort_in_die_inbox(): void
    {
        $item = app(CreateItem::class)->handle(['name' => 'Zelt']);

        $this->assertTrue($item->fresh()->is_in_inbox);
    }

    public function test_zirkelbezug_wirft_action_exception(): void
    {
        $bohrer = Item::factory()->inRoom()->create();
        $koffer = Item::factory()->accessoryOf($bohrer)->create();

        try {
            app(MoveItem::class)->toItem($bohrer, $koffer);
            $this->fail('ActionException erwartet');
        } catch (ActionException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('Zirkelbezug erkannt.', $e->getMessage());
        }

        $this->expectException(ActionException::class);
        app(UpdateItem::class)->handle($bohrer, ['parent_item_id' => $bohrer->id]);
    }

    public function test_volle_box_loeschen_wirft_400(): void
    {
        $box = Box::factory()->create();
        Item::factory()->inBox($box)->create();

        try {
            app(DeleteBox::class)->handle($box);
            $this->fail('ActionException erwartet');
        } catch (ActionException $e) {
            $this->assertSame(400, $e->status);
        }
        $this->assertModelExists($box);
    }

    public function test_raumsuche_schliesst_boxen_und_zubehoer_ein(): void
    {
        $user = User::factory()->create(['role' => 'viewer']);
        $keller = Room::factory()->create();
        $box = Box::factory()->create(['room_id' => $keller->id, 'is_in_inbox' => false]);

        $lose = Item::factory()->inRoom($keller)->create(['name' => 'Leiter']);
        $inBox = Item::factory()->inBox($box)->create(['name' => 'Bohrer']);
        $zubehoer = Item::factory()->accessoryOf($inBox)->create(['name' => 'Bohrerkoffer']);
        $zubehoer2 = Item::factory()->accessoryOf($zubehoer)->create(['name' => 'Bit']);
        Item::factory()->inRoom()->create(['name' => 'Woanders']);
        Item::factory()->create(['name' => 'Inbox']);

        $search = app(SearchItems::class);

        // API-Verhalten: nur lose im Raum
        $api = $search->paginate($user, ['room_id' => $keller->id]);
        $this->assertSame([$lose->id], $api->pluck('id')->all());

        // Für MCP: alles im Raum
        $alles = $search->paginate($user, ['room_id' => $keller->id], roomIncludesContents: true);
        $this->assertEqualsCanonicalizing(
            [$lose->id, $inBox->id, $zubehoer->id, $zubehoer2->id],
            $alles->pluck('id')->all()
        );
    }

    public function test_ungueltiger_status_wirft_422(): void
    {
        $this->expectException(ActionException::class);

        app(SearchItems::class)->baseQuery(null, ['status' => ['gestohlen']]);
    }

    public function test_id_resolver_kennt_zahl_und_anzeige_id(): void
    {
        $item = Item::factory()->create();
        $box = Box::factory()->create();
        $room = Room::factory()->create();

        $this->assertTrue(IdResolver::item($item->id)->is($item));
        $this->assertTrue(IdResolver::item('i' . $item->id)->is($item));
        $this->assertTrue(IdResolver::box('B' . $box->id)->is($box));
        $this->assertTrue(IdResolver::room('R' . $room->id)->is($room));
        $this->assertNull(IdResolver::box('B999'));
    }
}
