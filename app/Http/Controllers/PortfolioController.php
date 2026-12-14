<?php

namespace App\Http\Controllers;

use App\Actions\Portfolios\DeletePortfolioAction;
use App\Models\Portfolio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PortfolioController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | INDEX — list all portfolios for the authenticated user
    |--------------------------------------------------------------------------
    */

    public function index(): View
    {
        $portfolios = Portfolio::query()
            ->withCount(['files', 'assets'])
            ->with('clientRiskProfile')
            ->where('user_id', Auth::id())
            ->latest()
            ->get();

        return view('portfolio.manage', compact('portfolios'));
    }

    /*
    |--------------------------------------------------------------------------
    | CREATE — show the new portfolio form
    |--------------------------------------------------------------------------
    */

    public function create(): View
    {
        return view('portfolio.create');
    }

    /*
    |--------------------------------------------------------------------------
    | STORE — create a new named portfolio
    |--------------------------------------------------------------------------
    |
    | Enforces a per-user portfolio cap to prevent unlimited resource creation.
    |
    */

    public function store(Request $request): RedirectResponse
    {
        /*
        |--------------------------------------------------------------------------
        | 1. VALIDATION
        |--------------------------------------------------------------------------
        */

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'client_name' => ['nullable', 'string', 'max:255'],
        ]);

        /*
        |--------------------------------------------------------------------------
        | 2. PER-USER CAP — prevent unbounded portfolio creation
        |--------------------------------------------------------------------------
        */

        $count = Portfolio::where('user_id', Auth::id())->count();

        if ($count >= 20) {
            return redirect()
                ->route('portfolio.manage')
                ->with('error', 'You have reached the maximum of 20 portfolios.');
        }

        /*
        |--------------------------------------------------------------------------
        | 3. CREATE
        |--------------------------------------------------------------------------
        */

        Portfolio::create([
            'user_id' => Auth::id(),
            'name' => $validated['name'],
            'client_name' => $validated['client_name'] ?? null,
        ]);

        return redirect()
            ->route('portfolio.manage')
            ->with('success', 'Portfolio created.');
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE — rename a portfolio (must belong to the requesting user)
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, int $id): RedirectResponse
    {
        $portfolio = Portfolio::query()
            ->where('user_id', Auth::id())
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        $portfolio->update(['name' => $validated['name']]);

        return redirect()
            ->route('portfolio.manage')
            ->with('success', 'Portfolio renamed.');
    }

    /*
    |--------------------------------------------------------------------------
    | DESTROY — delete a portfolio, its files, reports and scores
    |--------------------------------------------------------------------------
    */

    public function destroy(int $id, DeletePortfolioAction $deletePortfolio): RedirectResponse
    {
        $portfolio = Portfolio::query()
            ->where('user_id', Auth::id())
            ->findOrFail($id);

        try {
            $deleted = $deletePortfolio->handle($portfolio);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('portfolio.manage')
                ->with('error', 'Could not delete portfolio. Please try again.');
        }

        if (! $deleted) {
            return redirect()
                ->route('portfolio.manage')
                ->with('error', 'This portfolio is still being processed. Please try again in a few minutes.');
        }

        return redirect()
            ->route('portfolio.manage')
            ->with('success', 'Portfolio deleted.');
    }
}
