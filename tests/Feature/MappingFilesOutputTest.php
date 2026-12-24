<?php

use Illuminate\Console\OutputStyle;
use Native\Mobile\Commands\RunCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

it('leaves mapping files alone for native:run, which has no --output', function () {
    config(['nativephp.android.build.generate_mapping_files' => true]);

    $command = new RunCommand;
    $command->setLaravel(app());

    $input = new ArrayInput([], $command->getDefinition());
    $command->setInput($input);
    $command->setOutput(new OutputStyle($input, new NullOutput));

    // It used to throw 'The "output" option does not exist.' after the build.
    (fn () => $this->copyMappingFilesToOutput('assembleRelease'))->call($command);
})->throwsNoExceptions();
