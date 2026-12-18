<?php

namespace Tests\Command;

use Ladb\CoreBundle\DataFixtures\UserFixtures;
use Ladb\CoreBundle\Entity\Blog\Post;
use Ladb\CoreBundle\Entity\Collection\Collection;
use Ladb\CoreBundle\Entity\Core\Comment;
use Ladb\CoreBundle\Entity\Core\Feedback;
use Ladb\CoreBundle\Entity\Core\Like;
use Ladb\CoreBundle\Entity\Core\Notification;
use Ladb\CoreBundle\Entity\Core\Review;
use Ladb\CoreBundle\Entity\Core\User;
use Ladb\CoreBundle\Entity\Core\Vote;
use Ladb\CoreBundle\Entity\Event\Event;
use Ladb\CoreBundle\Entity\Faq\Question as FaqQuestion;
use Ladb\CoreBundle\Entity\Find\Find;
use Ladb\CoreBundle\Entity\Howto\Article;
use Ladb\CoreBundle\Entity\Howto\Howto;
use Ladb\CoreBundle\Entity\Knowledge\Book;
use Ladb\CoreBundle\Entity\Knowledge\Provider;
use Ladb\CoreBundle\Entity\Knowledge\School;
use Ladb\CoreBundle\Entity\Knowledge\School\Testimonial;
use Ladb\CoreBundle\Entity\Knowledge\Software;
use Ladb\CoreBundle\Entity\Knowledge\Tool;
use Ladb\CoreBundle\Entity\Knowledge\Value\BaseValue;
use Ladb\CoreBundle\Entity\Knowledge\Wood;
use Ladb\CoreBundle\Entity\Message\Thread;
use Ladb\CoreBundle\Entity\Offer\Offer;
use Ladb\CoreBundle\Entity\Promotion\Graphic;
use Ladb\CoreBundle\Entity\Qa\Answer;
use Ladb\CoreBundle\Entity\Qa\Question;
use Ladb\CoreBundle\Entity\Wonder\Creation;
use Ladb\CoreBundle\Entity\Wonder\Plan;
use Ladb\CoreBundle\Entity\Wonder\Workshop;
use Ladb\CoreBundle\Entity\Workflow\Workflow;
use Ladb\CoreBundle\Model\DraftableInterface;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Utils\TypableUtils;
use Tests\WebTestCase;

/**
 * The pages of the contents of ladb:fixtures:volume, on two items per entity. It indexes nothing:
 * castor app:db:fixtures-volume fills the index, the lists are not tested here.
 */
final class VolumeFixturesTest extends WebTestCase
{
    private const COUNT = 2;

    /**
     * @var array<class-string, string>
     */
    private const SHOW_PAGES = [
        Answer::class => '/questions/reponses/%d',
        Article::class => '/pas-a-pas/articles/%d.html',
        Book::class => '/livres/%d.html',
        Collection::class => '/collections/%d.html',
        Creation::class => '/creations/%d.html',
        Event::class => '/evenements/%d.html',
        FaqQuestion::class => '/faq/%d.html',
        Find::class => '/trouvailles/%d.html',
        Graphic::class => '/promouvoir/%d.html',
        Howto::class => '/pas-a-pas/%d.html',
        Offer::class => '/annonces/%d.html',
        Plan::class => '/plans/%d.html',
        Post::class => '/blog/%d.html',
        Provider::class => '/fournisseurs/%d.html',
        Question::class => '/questions/%d.html',
        School::class => '/ecoles/%d.html',
        Software::class => '/logiciels/%d.html',
        Thread::class => '/messagerie/thread/%d',
        Tool::class => '/outils/%d.html',
        Wood::class => '/xylotheque/%d.html',
        Workflow::class => '/processus/%d.html',
        Workshop::class => '/ateliers/%d.html',
    ];

    /**
     * The contents counted by the public counters of UserMeta.
     *
     * @var array<string, class-string>
     */
    private const PUBLIC_COUNTERS = [
        'publicCreationCount' => Creation::class,
        'publicEventCount' => Event::class,
        'publicFindCount' => Find::class,
        'publicGraphicCount' => Graphic::class,
        'publicHowtoCount' => Howto::class,
        'publicOfferCount' => Offer::class,
        'publicPlanCount' => Plan::class,
        'publicQuestionCount' => Question::class,
        'publicWorkflowCount' => Workflow::class,
        'publicWorkshopCount' => Workshop::class,
    ];

    public function testThePagesOfTheContentsAnswer(): void
    {
        [$exitCode] = static::runCommandLine('ladb:fixtures:volume --count='.self::COUNT);
        self::assertSame(0, $exitCode);

        $paths = [];
        foreach (self::SHOW_PAGES as $class => $path) {
            $paths[] = sprintf($path, $this->lastId($class));
        }

        // The sender of the last thread: an account has to be in the thread to read it
        $username = static::getEntityManager()->find(Thread::class, $this->lastId(Thread::class))->getCreatedBy()->getUsername();
        $client = static::createClientAs($username);
        $client->followRedirects();

        foreach ([...$paths, '/@'.$username, '/notifications/', '/messagerie/'] as $path) {
            $client->request('GET', $path);
            self::assertSame(200, $client->getResponse()->getStatusCode(), $path);
        }
    }

    public function testTheCountersMatchTheInteractions(): void
    {
        static::runCommandLine('ladb:fixtures:volume --count='.self::COUNT);

        $om = static::getEntityManager();
        $creation = $om->find(Creation::class, $this->lastId(Creation::class));
        $criteria = ['entityType' => Creation::TYPE, 'entityId' => $creation->getId()];

        self::assertGreaterThan(0, $creation->getCommentCount());
        self::assertCount($creation->getCommentCount(), $om->getRepository(Comment::class)->findBy($criteria));
        self::assertCount($creation->getLikeCount(), $om->getRepository(Like::class)->findBy($criteria));

        $user = $creation->getUser();
        self::assertSame(
            $om->getRepository(Creation::class)->count(['user' => $user]),
            $user->getMeta()->getPublicCreationCount(),
        );
        self::assertNotSame([], $om->getRepository(Notification::class)->findBy(['user' => $user]));
    }

    /**
     * The counters of the accounts are those the site keeps (the increment*() of UserMeta, by its
     * controllers and managers), counted from the tables: what is under a draft does not count.
     * Those of the accounts of the set, and of the admin, who receives the likes of the posts and
     * FAQ questions of the set.
     */
    public function testTheCountersOfTheAccountsAreThoseOfTheSite(): void
    {
        static::runCommandLine('ladb:fixtures:volume --count='.self::COUNT);

        $om = static::getEntityManager();
        $om->clear();
        $users = $om->createQuery('SELECT u FROM '.User::class." u WHERE u.username LIKE 'membre%' OR u.username = :admin")
            ->setParameter('admin', UserFixtures::ADMIN)
            ->getResult();
        $unreadMessageCounts = $om->getRepository(Thread::class)->countUnreadMessageByUsers($users);
        $typableUtils = static::getContainer()->get(TypableUtils::NAME);
        $typableOf = static fn (Comment|Feedback|Like|Review|Vote $row): object => $typableUtils->findTypable($row->getEntityType(), $row->getEntityId());

        $expected = [];
        $actual = [];
        foreach ($users as $user) {
            $rowsOf = static fn (string $class): array => $om->getRepository($class)->findBy(['user' => $user]);
            $votes = $rowsOf(Vote::class);

            // Those whose increment*() in UserMeta also increments contributionCount
            $counters = [
                'answerCount' => self::countPublished($rowsOf(Answer::class), static fn (Answer $answer): Answer => $answer),
                'commentCount' => self::countPublished($rowsOf(Comment::class), $typableOf),
                'feedbackCount' => self::countPublished($rowsOf(Feedback::class), $typableOf),
                'proposalCount' => \count($rowsOf(BaseValue::class)),
                'reviewCount' => self::countPublished($rowsOf(Review::class), $typableOf),
                'testimonialCount' => \count($rowsOf(Testimonial::class)),
            ];
            foreach (self::PUBLIC_COUNTERS as $counter => $class) {
                $counters[$counter] = self::countPublished($rowsOf($class), static fn (object $content): object => $content);
            }
            $counters['contributionCount'] = array_sum($counters);

            $counters['recievedLikeCount'] = self::countPublished($om->getRepository(Like::class)->findBy(['entityUser' => $user]), $typableOf);
            $counters['positiveVoteCount'] = self::countPublished(array_filter($votes, static fn (Vote $vote): bool => $vote->getScore() > 0), $typableOf);
            $counters['negativeVoteCount'] = self::countPublished(array_filter($votes, static fn (Vote $vote): bool => $vote->getScore() < 0), $typableOf);
            $counters['unreadMessageCount'] = $unreadMessageCounts[$user->getId()] ?? 0;

            $expected[$user->getUsername()] = $counters;
            foreach (array_keys($counters) as $counter) {
                $actual[$user->getUsername()][$counter] = $user->getMeta()->{'get'.ucfirst($counter)}();
            }
        }

        self::assertSame($expected, $actual);
        self::assertNotSame([], array_filter($expected, static fn (array $counters): bool => $counters['contributionCount'] > 0));
    }

    /**
     * ladb:generate:contributioncounters counts as the site (#322): it changes no counter of the
     * set, nor of the fixtures.
     */
    public function testTheContributionCountersCommandChangesNothing(): void
    {
        static::runCommandLine('ladb:fixtures:volume --count='.self::COUNT);
        $metas = static::getUserMetas();

        [$exitCode, $output] = static::runCommandLine('ladb:generate:contributioncounters --force');

        self::assertSame(0, $exitCode, $output);
        self::assertSame($metas, static::getUserMetas());
    }

    /**
     * Published once and recently: ladb:cron:offers has nothing to do after a load.
     */
    public function testTheOffersAreLeftAloneByTheirCron(): void
    {
        static::runCommandLine('ladb:fixtures:volume --count='.self::COUNT);

        [$exitCode, $output] = static::runCommandLine('ladb:cron:offers --force');

        self::assertSame(0, $exitCode, $output);
        self::assertSame([], static::getSentEmailsByCommand());
        $offers = static::getEntityManager()->getRepository(Offer::class)->findAll();
        self::assertGreaterThan(self::COUNT, \count($offers));
        foreach ($offers as $offer) {
            self::assertFalse($offer->getIsDraft());
            self::assertSame(1, $offer->getPublishCount());
        }
    }

    /**
     * @param object[] $rows
     * @param callable(object): object $contentOf the content a row is on
     */
    private static function countPublished(array $rows, callable $contentOf): int
    {
        return \count(array_filter($rows, static fn (object $row): bool => self::isPublished($contentOf($row))));
    }

    /**
     * As the site counts it: not a draft, nor a private publication without draft (workflow,
     * collection). An answer is under its question.
     */
    private static function isPublished(object $content): bool
    {
        if ($content instanceof Answer) {
            return self::isPublished($content->getQuestion());
        }
        if ($content instanceof DraftableInterface) {
            return !$content->getIsDraft();
        }

        return !$content instanceof HiddableInterface || !$content->getIsPrivate();
    }

    /**
     * @param class-string $class
     */
    private function lastId(string $class): int
    {
        return (int) static::getEntityManager()->createQuery("SELECT MAX(e.id) FROM {$class} e")->getSingleScalarResult();
    }
}
