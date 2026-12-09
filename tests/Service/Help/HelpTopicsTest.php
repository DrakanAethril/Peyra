<?php

declare(strict_types=1);

namespace App\Tests\Service\Help;

use App\Service\Help\HelpLibrary;
use App\Service\Help\HelpTopics;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The « ? » of each screen (step 7.8): the table names routes that exist in the teacher space and
 * articles that exist; a screen the table does not name opens the contents page.
 */
final class HelpTopicsTest extends KernelTestCase
{
    public function testTheTableNamesOnlyRealScreensAndRealArticles(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $slugs = array_map(static fn ($article): string => $article->slug, self::getContainer()->get(HelpLibrary::class)->all());

        foreach (HelpTopics::table() as $route => $slug) {
            $found = $router->getRouteCollection()->get($route);
            self::assertNotNull($found, $route.': no such route.');
            self::assertTrue('/teacher' === $found->getPath() || str_starts_with($found->getPath(), '/teacher/'), $route.': not a screen of the teacher space.');
            self::assertContains($slug, $slugs, $route.' names the article « '.$slug.' », which does not exist.');
        }
    }

    public function testEveryGetScreenOfTheTeacherSpaceHasAnArticleOrOpensTheContents(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $withArticle = [];
        $withoutArticle = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $methods = $route->getMethods();
            if (!str_starts_with($route->getPath(), '/teacher') || ([] !== $methods && !\in_array('GET', $methods, true)) || str_starts_with($name, 'app_help')) {
                continue;
            }
            if (null === HelpTopics::slugFor($name)) {
                $withoutArticle[] = $name;
            } else {
                $withArticle[] = $name;
            }
        }

        self::assertNotEmpty($withArticle);
        self::assertContains('app_library_colleagues', $withoutArticle, 'The colleague picker\'s data route is no screen: it opens the contents.');
        self::assertSame('parametres-reglementaires', HelpTopics::slugFor('app_regulatory'));
        self::assertSame('annees-scolaires', HelpTopics::slugFor('app_admin_years'));
        self::assertSame('bibliotheque-commune', HelpTopics::slugFor('app_library_shares'));
        self::assertSame('mission-sur-sage', HelpTopics::slugFor('app_mission_sage_matches'));
        self::assertSame('mission-sur-sage', HelpTopics::slugFor('app_mission_sage_batch'));
        self::assertNull(HelpTopics::slugFor(null));
        self::assertSame('distribuer', HelpTopics::slugFor('app_library_distribute'));
        self::assertSame('faire-passer-une-epreuve', HelpTopics::slugFor('app_exam_live'));
        self::assertSame('faire-passer-une-epreuve', HelpTopics::slugFor('app_teacher_class_exams'));
        self::assertSame('creer-un-dossier-avec-claude', HelpTopics::slugFor('app_library_new_claude'));
        self::assertSame('creer-un-dossier-avec-claude', HelpTopics::slugFor('app_library_build'));
    }
}
