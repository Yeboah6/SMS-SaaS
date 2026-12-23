<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/', 'portal/home')->middleware('can:portal.access')->name('home');
