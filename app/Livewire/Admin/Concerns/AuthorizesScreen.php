<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Concerns;

/**
 * An admin screen checks who may see it on every request, not only when it
 * first opens. mount() runs once, on the page load; a Livewire update (a
 * search, a sort, a refresh) only hydrates the component and renders it again,
 * so a check kept in mount() alone would let a copied snapshot render the
 * screen's data for anyone. The route's role, permission and verified
 * middleware are re-applied on updates too (AppServiceProvider), so this is the
 * second line: the screen's own policy check, run before any update or call.
 */
trait AuthorizesScreen
{
    /**
     * Throw an AuthorizationException (403) unless the signed-in user may see this screen.
     */
    abstract protected function authorizeScreen(): void;

    /**
     * Every update request: after the snapshot's properties are restored, before
     * any property update, action or render.
     */
    public function hydrateAuthorizesScreen(): void
    {
        $this->authorizeScreen();
    }
}
