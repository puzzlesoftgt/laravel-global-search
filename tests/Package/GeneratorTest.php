<?php

namespace PuzzleSoft\GlobalSearch\Tests\Package;

use PuzzleSoft\GlobalSearch\Commands\GlobalSearchCommand;
use PuzzleSoft\GlobalSearch\Tests\TestCase;

/** Every test generates into its own temporary app/ directory. */
class GeneratorTest extends TestCase
{
    public function test_it_generates_a_working_command(): void
    {
        $class = 'Invoice'.bin2hex(random_bytes(4)).'Search';

        $this->artisan('make:global-search', ['name' => $class])->assertSuccessful();

        $file = $this->temporary.'/app/Search/'.$class.'.php';
        $this->assertFileExists($file);
        $this->assertStringNotContainsString('{{', file_get_contents($file));

        require $file;
        $command = 'App\\Search\\'.$class;

        $this->assertTrue(is_subclass_of($command, GlobalSearchCommand::class));
        $this->assertStringStartsWith('Invoice', $command::name());
        $this->assertTrue((new $command)->authorized());
        $this->assertCount(0, (new $command)->search('text'));

        $this->register($command);
        $this->assertSame([], $this->returned('searchAll', 'text'));
    }

    public function test_it_does_not_overwrite_without_force(): void
    {
        $file = $this->temporary.'/app/Search/OrdersSearch.php';
        mkdir(dirname($file));
        file_put_contents($file, 'mine');

        $this->artisan('make:global-search', ['name' => 'OrdersSearch']);
        $this->assertSame('mine', file_get_contents($file));

        $this->artisan('make:global-search', ['name' => 'OrdersSearch', '--force' => true])->assertSuccessful();
        $this->assertStringContainsString("return 'Orders Search';", file_get_contents($file));
    }

    public function test_it_writes_only_to_the_temporary_application(): void
    {
        $this->artisan('make:global-search', ['name' => 'IsolatedSearch'])->assertSuccessful();

        $this->assertFileExists($this->temporary.'/app/Search/IsolatedSearch.php');
        $this->assertFileDoesNotExist($this->app->basePath('app/Search/IsolatedSearch.php'));
    }
}
