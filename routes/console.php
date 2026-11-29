<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('pos:about', function (): void {
    $this->info('POS-DMASIV — UMKM Inventory, POS & Event Management');
})->purpose('Display POS-DMASIV application information');
