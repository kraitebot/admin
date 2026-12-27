<?php

declare(strict_types=1);

use App\Models\User;

beforeEach(function (): void {
    prepareCoreBillingSchema();
});

function platformShellTrader(): User
{
    return User::factory()->create(['is_admin' => false]);
}

it('answers not found on the removed prototype address', function (): void {
    $this->actingAs(platformShellTrader())
        ->get('https://admin.kraite.test/2')
        ->assertNotFound();
});

it('no longer serves addresses that no screen or app called', function (): void {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get('https://admin.kraite.test/system/revenue')->assertNotFound();
    $this->get('https://admin.kraite.test/system/sql-query/tables')->assertNotFound();
});

it('reads the light and dark choice from one shared store on every shell part', function (): void {
    $html = $this->actingAs(platformShellTrader())
        ->get('https://admin.kraite.test/profile')
        ->assertSuccessful()
        ->getContent();

    expect($html)
        ->toContain('$store.theme.toggle()')
        ->not->toContain('contentDark = !contentDark')
        ->not->toContain("localStorage.getItem('kraite-content-theme')");
});

it('keeps one header clock running however often the kept top bar starts again', function (): void {
    $this->actingAs(platformShellTrader())
        ->get('https://admin.kraite.test/profile')
        ->assertSee('clearInterval(this.$el.kraiteClock)', false)
        ->assertSee('destroy()', false);
});

it('lets the sign-in page scroll on short screens', function (): void {
    $html = $this->get('https://admin.kraite.test/login')->assertSuccessful()->getContent();

    expect($html)->toMatch('/<body class="[^"]*\\boverflow-y-auto\\b/');
});

it('keeps the signed-in shell from scrolling as a whole page', function (): void {
    $this->actingAs(platformShellTrader())
        ->get('https://admin.kraite.test/profile')
        ->assertSee('<body>', false);
});
