<?php

declare(strict_types=1);

arch()->preset()->php();

arch()->preset()->security();

arch('debugging helpers are not used')
    ->expect(['dd', 'dump', 'ray'])
    ->not->toBeUsed();

arch('every class uses strict types')
    ->expect('Motomedialab\OpenObserveLogger')
    ->toUseStrictTypes();

arch('every class is final')
    ->expect('Motomedialab\OpenObserveLogger')
    ->classes()
    ->toBeFinal();

arch('the package never uses the Http facade, which would recurse into its own recorder')
    ->expect('Illuminate\Support\Facades\Http')
    ->not->toBeUsedIn('Motomedialab\OpenObserveLogger');
