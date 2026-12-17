<?php

declare(strict_types=1);

namespace Samwilson\Basildon;

use Samwilson\Basildon\Command\BuildCommand;
use Samwilson\Basildon\Command\WriteCommand;
use Symfony\Component\Console\Application;

final class ConsoleApplication extends Application
{
    public function __construct(string $name = 'Basildon')
    {
        parent::__construct($name);

        $this->addCommand(new BuildCommand());
        $this->addCommand(new WriteCommand());
    }
}
