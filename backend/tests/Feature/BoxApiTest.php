<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use Tests\TestCase;

class BoxApiTest extends TestCase
{
    public function test_box_ohne_raum_landet_in_der_inbox(): void
    {
        $this->actingAsRole('editor');

        $response = $this->postJson('/api/boxes', ['name' => 'Werkzeugkiste'])->assertCreated();

        $box = Box::find($response->json('data.id'));
        $this->assertTrue($box->is_in_inbox);
        $this->assertNull($box->room_id);
    }

    public function test_box_mit_raum_anlegen(): void
    {
        $this->actingAsRole('editor');
        $room = Room::factory()->create();

        $response = $this->postJson('/api/boxes', ['name' => 'Werkzeugkiste', 'room_id' => $room->id])
            ->assertCreated()
            ->assertJsonPath('data.room.id', $room->id);

        $this->assertFalse(Box::find($response->json('data.id'))->is_in_inbox);
    }

    public function test_box_mit_unbekanntem_raum_ist_ungueltig(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/boxes', ['name' => 'X', 'room_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('room_id');
    }

    public function test_viewer_darf_keine_box_anlegen(): void
    {
        $this->actingAsRole('viewer');

        $this->postJson('/api/boxes', ['name' => 'X'])->assertForbidden();
    }

    public function test_box_aus_inbox_in_raum_stellen_und_zurueck(): void
    {
        $this->actingAsRole('editor');
        $box = Box::factory()->inInbox()->create();
        $room = Room::factory()->create();

        $this->postJson("/api/boxes/{$box->id}/assign-room", ['room_id' => $room->id])->assertOk();
        $box->refresh();
        $this->assertSame($room->id, $box->room_id);
        $this->assertFalse($box->is_in_inbox);

        $this->postJson("/api/boxes/{$box->id}/move-to-inbox")->assertOk();
        $box->refresh();
        $this->assertNull($box->room_id);
        $this->assertTrue($box->is_in_inbox);
    }

    public function test_inhalt_einer_box_auflisten(): void
    {
        $this->actingAsRole('viewer');
        $box = Box::factory()->create();
        Item::factory()->inBox($box)->create(['name' => 'Hammer']);
        Item::factory()->inBox($box)->withStatus('entsorgt')->create(['name' => 'Alter Hammer']);
        Item::factory()->inRoom()->create(['name' => 'Anderswo']);

        $this->getJson("/api/boxes/{$box->id}/items")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Hammer');
    }

    public function test_admin_loescht_leere_box(): void
    {
        $this->actingAsRole('admin');
        $box = Box::factory()->create();

        $this->deleteJson("/api/boxes/{$box->id}")->assertOk();

        $this->assertModelMissing($box);
    }

    public function test_volle_box_wird_nicht_geloescht(): void
    {
        $this->actingAsRole('admin');
        $box = Box::factory()->create();
        Item::factory()->inBox($box)->create();

        $this->deleteJson("/api/boxes/{$box->id}")->assertStatus(400);

        $this->assertModelExists($box);
    }

    public function test_editor_darf_keine_box_loeschen(): void
    {
        $this->actingAsRole('editor');
        $box = Box::factory()->create();

        $this->deleteJson("/api/boxes/{$box->id}")->assertForbidden();
    }
}
