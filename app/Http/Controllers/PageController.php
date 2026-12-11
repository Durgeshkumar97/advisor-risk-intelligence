<?php

namespace App\Http\Controllers;

use App\Services\SampleReport;

class PageController extends Controller
{
    public function home()
    {
        if (auth()->check()) {
            return redirect()->route('dashboard');
        }

        // The illustrative report on the landing page: the engine's output for
        // an invented portfolio, built in memory (no database, no HTTP).
        return view('home', ['sample' => SampleReport::build()]);
    }
}
