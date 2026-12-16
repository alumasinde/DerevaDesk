<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $router = new Router();
        $router->get('/', ['Home', 'index'], 'home');
        $router->group('/s/{school}/app', ['auth'], static function (Router $r): void {
            $r->get('/learners/{id}', ['Learners', 'show'], 'learners.show', ['can:learners.view']);
            $r->post('/learners/{id}', ['Learners', 'update'], 'learners.update');
        });
        return $router;
    }

    public function testMatchesWithParamsAndGroupMiddleware(): void
    {
        $match = $this->router()->match('GET', '/s/demo/app/learners/12');
        self::assertNotNull($match);
        self::assertSame(['school' => 'demo', 'id' => '12'], $match['params']);
        self::assertSame(['auth', 'can:learners.view'], $match['route']['middleware']);
    }

    public function testNumericIdsOnlyAndMethodNotAllowed(): void
    {
        $router = $this->router();
        self::assertNull($router->match('GET', '/s/demo/app/learners/abc'));
        $notAllowed = false;
        self::assertNull($router->match('DELETE', '/s/demo/app/learners/5', $notAllowed));
        self::assertTrue($notAllowed);
        self::assertNotNull($router->match('HEAD', '/'));
    }

    public function testBuildsUrlsWithQueryStrings(): void
    {
        $router = $this->router();
        self::assertSame('/s/demo/app/learners/7?tab=pay', $router->url('learners.show', ['school' => 'demo', 'id' => 7, 'tab' => 'pay', 'empty' => '']));
        $this->expectException(\InvalidArgumentException::class);
        $router->url('learners.show', ['school' => 'demo']);
    }
}
