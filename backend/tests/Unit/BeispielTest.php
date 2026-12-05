<?php

namespace Tests\Unit;

use App\Models\Item;
use PHPUnit\Framework\TestCase;

class BeispielTest extends TestCase
{
    public function test_status_werte_enthalten_aktiv(): void
    {
        $this->assertContains('aktiv', Item::STATUS_VALUES);
    }
}
