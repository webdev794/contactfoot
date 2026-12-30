<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // B278: tests never write into the folder's real storage (e.g. DemoSeeder's demo PDFs):
        // the two app disks are fakes under storage/framework/testing (git-ignored, emptied per test).
        Storage::fake('local');
        Storage::fake('public');
    }
}
