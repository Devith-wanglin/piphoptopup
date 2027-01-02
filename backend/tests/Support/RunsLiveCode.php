<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * For tests of the code that talks to real suppliers and banks. The suite runs with SERVICE_MODE=mock, where that code is replaced by
 * mocks. Here it runs as on the server, but every request is faked, and TestCase refuses all others.
 */
trait RunsLiveCode
{
    /**
     * Laravel calls it right after the start of the app, where the mock mode has replaced the settings of GameCore.
     */
    protected function setUpRunsLiveCode(): void
    {
        config(['services.mode' => 'live', 'services.gamecore' => (require config_path('services.php'))['gamecore']]);
    }
}
