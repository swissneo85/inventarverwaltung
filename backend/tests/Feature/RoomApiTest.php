<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use Tests\TestCase;

class RoomApiTest extends TestCase
{
    public function test_viewer_sieht_raeume_mit_anzahl(): void
    {
        $this->actingAsRole('viewer');
        $room = Room::factory()->create(['name' => 'Keller']);
        Box::factory()->create(['room_id' => $room->id]);
        Item::factory()->inRoom($room)->count(2)->create();

        $this->getJson('/api/rooms')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Keller')
            ->assertJsonPath('data.0.items_count', 2)
            ->assertJsonPath('data.0.boxes_count', 1);
    }

    public function test_raum_per_display_id_anzeigen(): void
    {
        $this->actingAsRole('viewer');
        $room = Room::factory()->create();

        $this->getJson("/api/rooms/R{$room->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $room->id)
            ->assertJsonPath('data.display_id', "R{$room->id}");
    }

    public function test_unbekannter_raum_gibt_404(): void
    {
        $this->actingAsRole('viewer');

        $this->getJson('/api/rooms/999')->assertNotFound();
    }

    public function test_editor_legt_raum_an(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/rooms', ['name' => 'Estrich'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Estrich');

        $this->assertDatabaseHas('rooms', ['name' => 'Estrich']);
    }

    public function test_raum_ohne_namen_ist_ungueltig(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/rooms', [])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_viewer_darf_keinen_raum_anlegen(): void
    {
        $this->actingAsRole('viewer');

        $this->postJson('/api/rooms', ['name' => 'Estrich'])->assertForbidden();
        $this->assertDatabaseCount('rooms', 0);
    }

    public function test_editor_benennt_raum_um(): void
    {
        $this->actingAsRole('editor');
        $room = Room::factory()->create(['name' => 'Alt']);

        $this->putJson("/api/rooms/{$room->id}", ['name' => 'Neu'])->assertOk();

        $this->assertSame('Neu', $room->fresh()->name);
    }

    public function test_admin_loescht_leeren_raum(): void
    {
        $this->actingAsRole('admin');
        $room = Room::factory()->create();

        $this->deleteJson("/api/rooms/{$room->id}")->assertOk();

        $this->assertModelMissing($room);
    }

    public function test_editor_darf_keinen_raum_loeschen(): void
    {
        $this->actingAsRole('editor');
        $room = Room::factory()->create();

        $this->deleteJson("/api/rooms/{$room->id}")->assertForbidden();
        $this->assertModelExists($room);
    }

    public function test_raum_mit_inhalt_wird_nicht_geloescht(): void
    {
        $this->actingAsRole('admin');
        $mitGegenstand = Room::factory()->create();
        Item::factory()->inRoom($mitGegenstand)->create();
        $mitBox = Room::factory()->create();
        Box::factory()->create(['room_id' => $mitBox->id]);

        $this->deleteJson("/api/rooms/{$mitGegenstand->id}")->assertStatus(400);
        $this->deleteJson("/api/rooms/{$mitBox->id}")->assertStatus(400);

        $this->assertModelExists($mitGegenstand);
        $this->assertModelExists($mitBox);
    }
}
