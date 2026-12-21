<?php

namespace Tests\Support;

/**
 * Renders a full signed-in page (header, app shell, footer) in a feature test. The header reads the theme
 * directories under public/ and a few server variables, which a CLI test run does not have.
 */
trait PageRenderTrait
{
    protected function renderPage(string $uri, ?array $params = null, string $method = 'get'): string
    {
        $server = $_SERVER;
        $_SERVER += ['SERVER_SOFTWARE' => 'PHPUnit', 'SERVER_PORT' => '80', 'HTTP_USER_AGENT' => 'PHPUnit'];
        $workingDirectory = getcwd();
        chdir(FCPATH);
        $createdThemeDirectories = [];

        foreach (['resources', 'resources/bootswatch'] as $directory) {
            if (! is_dir($directory)) {
                mkdir($directory);
                $createdThemeDirectories[] = $directory;
            }
        }

        try {
            $response = $this->{$method}($uri, $params);
            $response->assertStatus(200);

            // TestResponse::getBody() returns the DOM re-serialized by libxml, which rewrites inline scripts.
            return $response->response()->getBody();
        } finally {
            foreach (array_reverse($createdThemeDirectories) as $directory) {
                rmdir($directory);
            }
            chdir($workingDirectory);
            $_SERVER = $server;
        }
    }
}
