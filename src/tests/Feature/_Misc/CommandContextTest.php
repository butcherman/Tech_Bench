<?php

namespace Tests\Feature\_Misc;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class CommandContextTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Test that Trace Context is added to a Console Command
    |---------------------------------------------------------------------------
    */
    public function test_context_addition(): void
    {
        Context::shouldReceive('add')->once();

        Event::dispatch(new CommandStarting(
            'auth:clear-validation-codes',
            new ArrayInput([]),
            new NullOutput
        ));
    }
}
