<?php

namespace Tests\Command;

use Ladb\CoreBundle\DataFixtures\UserFixtures;
use Ladb\CoreBundle\Entity\Core\Comment;
use Ladb\CoreBundle\Entity\Core\UserMeta;
use Ladb\CoreBundle\Entity\Qa\Answer;
use Ladb\CoreBundle\Entity\Wonder\Creation;
use Tests\WebTestCase;
use Tests\XhrTrait;

/**
 * ladb:generate:contributioncounters counts as the site keeps the counters (the increment*() of
 * UserMeta), so that it changes nothing where the site kept them, and puts back the wrong ones
 * (#322).
 */
final class ContributionCountersTest extends WebTestCase
{
    use XhrTrait;

    /**
     * The counters of the fixtures are kept by the site: FixtureFactory goes through its managers
     * and utils.
     */
    public function testChangesNothingOnTheFixtures(): void
    {
        $metas = static::getUserMetas();

        [$exitCode, $output] = static::runCommandLine('ladb:generate:contributioncounters --force');

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('0 counters updated.', $output);
        self::assertSame($metas, static::getUserMetas());
    }

    /**
     * What is under an unpublished content stops counting, for the site and for the command: the
     * comments, feedback, answer and votes of a creation, a question (and the comment of one of
     * its answers), a workflow, a collection and a post.
     */
    public function testChangesNothingOnTheDrafts(): void
    {
        $answer = static::getEntityManager()->getRepository(Answer::class)->findOneBy(['question' => 1, 'user' => static::findUser(UserFixtures::USER2)]);
        $parameters = ['entityType' => Answer::TYPE, 'entityId' => $answer->getId(), 'parentId' => 0];
        $commentCount = static::getUserMetas()[UserFixtures::ADMIN]['comment_count'];
        $client = static::createClientAs(UserFixtures::ADMIN);
        $crawler = static::xhr($client, 'GET', static::generatePath('core_comment_new', $parameters));
        $form = $crawler->filter(sprintf('form[action="%s"]', static::generatePath('core_comment_create', $parameters)))->form();
        $form[sprintf('ladb_comment_%d_%d_0[body]', Answer::TYPE, $answer->getId())] = 'Un commentaire sur une réponse.';
        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame($commentCount + 1, static::getUserMetas()[UserFixtures::ADMIN]['comment_count']);

        foreach (['core_blog_post', 'core_collection', 'core_creation', 'core_qa_question', 'core_workflow'] as $routePrefix) {
            $client = static::createClientAs(UserFixtures::ADMIN);
            $client->request('GET', static::generatePath($routePrefix.'_unpublish', ['id' => 1, 'rtu' => '/']));
            self::assertSame(302, $client->getResponse()->getStatusCode(), $routePrefix);
        }
        $metas = static::getUserMetas();
        self::assertSame($commentCount, $metas[UserFixtures::ADMIN]['comment_count']);
        self::assertSame(0, $metas[UserFixtures::USER2]['feedback_count']);

        [$exitCode, $output] = static::runCommandLine('ladb:generate:contributioncounters --force');

        self::assertSame(0, $exitCode, $output);
        // The site takes back only the top-level comments of an unpublished content
        // (CommentableUtils::incrementUsersCommentCount()): the reply of "user" on the creation
        // still counts for it. Not for the command: a reply posted on a draft does not count
        // (CommentableUtils::_isCounted()), and the site gives back only the top-level comments
        // at the publication
        self::assertNotNull(static::getEntityManager()->getRepository(Comment::class)->findOneBy(['entityType' => Creation::TYPE, 'entityId' => 1, 'user' => static::findUser(UserFixtures::USER)])->getParent());
        $expected = $metas;
        --$expected[UserFixtures::USER]['comment_count'];
        --$expected[UserFixtures::USER]['contribution_count'];
        self::assertSame($expected, static::getUserMetas(), 'The site takes back the replies of an unpublished content now: remove this difference.');
    }

    /**
     * Wrong counters, as #320 and #321 left them, and NULL (a nullable column): listed without
     * --force, written with it.
     */
    public function testPutsBackTheWrongCounters(): void
    {
        $metas = static::getUserMetas();
        $wrongCounters = [
            UserFixtures::USER => ['contribution_count' => 25, 'private_creation_count' => 3, 'proposal_count' => 0, 'public_collection_count' => 0],
            UserFixtures::USER2 => ['answer_count' => 0, 'comment_count' => -1, 'contribution_count' => -1, 'feedback_count' => null],
        ];
        $connection = static::getEntityManager()->getConnection();
        $wrongMetas = $metas;
        foreach ($wrongCounters as $username => $counters) {
            $connection->update('tbl_core_user_meta', $counters, ['id' => $metas[$username]['id']]);
            $wrongMetas[$username] = array_replace($wrongMetas[$username], $counters);
        }
        self::assertSame($wrongMetas, static::getUserMetas());

        [$exitCode, $output] = static::runCommandLine('ladb:generate:contributioncounters --verbose');

        self::assertSame(0, $exitCode, $output);
        self::assertSame($wrongMetas, static::getUserMetas());
        foreach ($wrongCounters as $username => $counters) {
            foreach ($counters as $counter => $value) {
                self::assertMatchesRegularExpression(sprintf('/^%s \[\d+ accounts\]\n(?: - .*\n)*? - %s: %s → %d$/m', $counter, $username, $value ?? 'NULL', $metas[$username][$counter]), $output);
            }
        }
        self::assertStringContainsString('8 counters to update: run with --force to write them.', $output);

        [$exitCode, $output] = static::runCommandLine('ladb:generate:contributioncounters --force');

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('8 counters updated.', $output);
        self::assertSame($metas, static::getUserMetas());
    }

    /**
     * UserMeta::CONTRIBUTION_COUNTERS, that the command sums in contribution_count, lists the
     * counters whose increment*() also increments it.
     */
    public function testTheContributionCountersAreThoseOfUserMeta(): void
    {
        $metadata = static::getEntityManager()->getClassMetadata(UserMeta::class);

        $counters = [];
        foreach ((new \ReflectionClass(UserMeta::class))->getMethods() as $method) {
            if (!preg_match('/^increment(\w+Count)$/', $method->getName(), $matches) || 'incrementContributionCount' === $method->getName()) {
                continue;
            }
            $meta = new UserMeta();
            $method->invoke($meta);
            if (0 !== $meta->getContributionCount()) {
                $counters[] = $metadata->getColumnName(lcfirst($matches[1]));
            }
        }
        sort($counters);

        self::assertSame($counters, UserMeta::CONTRIBUTION_COUNTERS);
    }
}
