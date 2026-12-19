<?php

namespace Tests\Qa;

use Ladb\CoreBundle\DataFixtures\UserFixtures;
use Ladb\CoreBundle\Entity\Core\Activity\Answer as AnswerActivity;
use Ladb\CoreBundle\Entity\Core\Comment;
use Ladb\CoreBundle\Entity\Core\Vote;
use Ladb\CoreBundle\Entity\Qa\Answer;
use Ladb\CoreBundle\Entity\Qa\Question;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Form;
use Tests\WebTestCase;
use Tests\XhrTrait;

/**
 * The answers to the question of the fixtures (id 1, of "user"): "user2" answers it, "user"
 * votes for the answer. Except the deletion and the best answer, the actions are XHR.
 */
final class AnswerTest extends WebTestCase
{
    use XhrTrait;

    private const QUESTION_ID = 1;

    /**
     * What the answer counts for the accounts, once "admin" voted it down with a reason (a
     * comment): see voteDownWithReason().
     */
    private const ANSWER_COUNTERS = [
        UserFixtures::ADMIN => ['comment' => 1, 'contribution' => 1, 'negativeVote' => 1],
        UserFixtures::USER => ['positiveVote' => 1],
        UserFixtures::USER2 => ['answer' => 1, 'contribution' => 1],
    ];

    /**
     * What the published question counts for the accounts: its answer, and the comment and the
     * like of "user2" on the question.
     */
    private const QUESTION_COUNTERS = [
        UserFixtures::ADMIN => ['comment' => 1, 'contribution' => 1, 'negativeVote' => 1],
        UserFixtures::USER => ['contribution' => 1, 'positiveVote' => 1, 'publicQuestion' => 1, 'recievedLike' => 1],
        UserFixtures::USER2 => ['answer' => 1, 'comment' => 1, 'contribution' => 2, 'sentLike' => 1],
    ];

    public function testCreate(): void
    {
        $question = $this->findQuestion();
        $answerCount = $question->getAnswerCount();
        $userAnswerCount = static::findUser(UserFixtures::ADMIN)->getMeta()->getAnswerCount();

        $client = static::createClientAs(UserFixtures::ADMIN);
        $this->submitNewForm($client, 'Du chêne, mais pas en contact avec l\'eau.');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $answer = $this->findAnswer(UserFixtures::ADMIN);
        self::assertNotNull($answer);
        self::assertSame($answerCount + 1, $this->findQuestion()->getAnswerCount());
        self::assertSame($userAnswerCount + 1, static::findUser(UserFixtures::ADMIN)->getMeta()->getAnswerCount());
        self::assertCount(1, static::getEntityManager()->getRepository(AnswerActivity::class)->findBy(['answer' => $answer]));
        // A web push notification to the author of the question
        self::assertCount(1, $client->getContainer()->get('tests.webpush_notification_transport')->getSent());
    }

    /**
     * Its author answers too, without a web push notification to itself.
     */
    public function testCreateAsTheAuthorOfTheQuestion(): void
    {
        $client = static::createClientAs(UserFixtures::USER);
        $this->submitNewForm($client, 'Finalement, j\'ai pris du frêne.');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertNotNull($this->findAnswer(UserFixtures::USER));
        self::assertCount(0, $client->getContainer()->get('tests.webpush_notification_transport')->getSent());
    }

    /**
     * Its author does not thank in an answer: the comments are for that.
     */
    public function testCreateThanksAsTheAuthorOfTheQuestion(): void
    {
        $client = static::createClientAs(UserFixtures::USER);
        $this->submitNewForm($client, 'Merci à tous pour vos réponses !');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertNotCount(0, $client->getCrawler()->filter('.has-error, .alert-danger'));
        self::assertNull($this->findAnswer(UserFixtures::USER));
    }

    public function testCreateInvalid(): void
    {
        $answerCount = $this->findQuestion()->getAnswerCount();

        $client = static::createClientAs(UserFixtures::ADMIN);
        $this->submitNewForm($client, '');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertNull($this->findAnswer(UserFixtures::ADMIN));
        self::assertSame($answerCount, $this->findQuestion()->getAnswerCount());
    }

    /**
     * One answer per user and question.
     */
    public function testCreateTwice(): void
    {
        $form = $this->getNewForm(static::createClientAs(UserFixtures::ADMIN));
        $form['ladb_qa_answer[bodyBlocks][0][body]'] = 'Une seconde réponse.';

        $client = static::createClientAs(UserFixtures::USER2);
        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertCount(1, static::getEntityManager()->getRepository(Answer::class)->findBy(['question' => self::QUESTION_ID, 'user' => static::findUser(UserFixtures::USER2)]));
    }

    public function testCreateOnLockedQuestion(): void
    {
        $client = static::createClientAs(UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_question_lock', ['id' => self::QUESTION_ID]));
        self::assertSame(302, $client->getResponse()->getStatusCode());

        $client = static::createClientAs(UserFixtures::ADMIN);
        static::xhr($client, 'GET', static::generatePath('core_qa_answer_new', ['id' => self::QUESTION_ID]));

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testCreateAsAnonymous(): void
    {
        $client = static::createClient();
        static::xhr($client, 'POST', static::generatePath('core_qa_answer_create', ['id' => self::QUESTION_ID]));

        self::assertTrue($client->getResponse()->isRedirect());
        self::assertStringEndsWith('/login', $client->getResponse()->headers->get('Location'));
    }

    /**
     * Nobody answers a draft question, neither its author nor the admins, who see it: its page has
     * no button for it.
     *
     * @dataProvider provideAccounts
     */
    public function testNewOnDraftQuestion(string $username): void
    {
        $this->unpublishQuestion();
        $title = $this->findQuestion()->getTitle();

        $client = static::createClientAs($username);
        static::xhr($client, 'GET', static::generatePath('core_qa_answer_new', ['id' => self::QUESTION_ID]));

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertStringNotContainsString($title, $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAccounts(): iterable
    {
        yield 'other account' => [UserFixtures::USER2];
        yield 'author of the question' => [UserFixtures::USER];
        yield 'admin' => [UserFixtures::ADMIN];
    }

    /**
     * "user2" answers again, by the form it opened on the published question: refused once the
     * question is a draft, nothing counted nor notified.
     *
     * @dataProvider provideQuestionStates
     */
    public function testCreateOnDraftQuestion(bool $unpublished): void
    {
        $client = static::createClientAs(UserFixtures::USER2);
        $client->request('GET', static::generatePath('core_qa_answer_delete', ['id' => $this->findAnswer(UserFixtures::USER2)->getId()]));
        self::assertSame(302, $client->getResponse()->getStatusCode());
        $form = $this->getNewForm($client);
        $form['ladb_qa_answer[bodyBlocks][0][body]'] = 'Du frêne, bien huilé.';
        if ($unpublished) {
            $this->unpublishQuestion();
        }
        $expected = $this->getCounters();
        $answerCount = $this->findQuestion()->getAnswerCount();

        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());

        $sent = $client->getContainer()->get('tests.webpush_notification_transport')->getSent();
        if ($unpublished) {
            self::assertSame(404, $client->getResponse()->getStatusCode());
            self::assertNull($this->findAnswer(UserFixtures::USER2));
            self::assertCount(0, $sent);
        } else {
            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertNotNull($this->findAnswer(UserFixtures::USER2));
            self::assertCount(1, $sent);
            ++$expected[UserFixtures::USER2]['answer'];
            ++$expected[UserFixtures::USER2]['contribution'];
            ++$answerCount;
        }
        self::assertSame($expected, $this->getCounters());
        self::assertSame($answerCount, $this->findQuestion()->getAnswerCount());
    }

    /**
     * @dataProvider provideEditors
     */
    public function testEdit(string $username, int $status): void
    {
        $client = static::createClientAs($username);
        static::xhr($client, 'GET', static::generatePath('core_qa_answer_edit', ['id' => $this->findAnswer(UserFixtures::USER2)->getId()]));

        self::assertSame($status, $client->getResponse()->getStatusCode());
    }

    /**
     * The author of the answer and the admins, not the one of the question.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function provideEditors(): iterable
    {
        yield 'author' => [UserFixtures::USER2, 200];
        yield 'author of the question' => [UserFixtures::USER, 404];
        yield 'admin' => [UserFixtures::ADMIN, 200];
    }

    public function testUpdate(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();
        $form = $this->getEditForm(static::createClientAs(UserFixtures::USER2), $id);
        $form['ladb_qa_answer[bodyBlocks][0][body]'] = 'Le frêne aussi, bien huilé.';

        $client = static::createClientAs(UserFixtures::USER2);
        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame('Le frêne aussi, bien huilé.', $this->findAnswer(UserFixtures::USER2)->getBodyBlocks()->first()->getBody());
    }

    public function testUpdateAsOtherUser(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();
        $form = $this->getEditForm(static::createClientAs(UserFixtures::ADMIN), $id);
        $form['ladb_qa_answer[bodyBlocks][0][body]'] = 'Le frêne aussi, bien huilé.';

        $client = static::createClientAs(UserFixtures::USER);
        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertNotSame('Le frêne aussi, bien huilé.', $this->findAnswer(UserFixtures::USER2)->getBodyBlocks()->first()->getBody());
    }

    /**
     * @dataProvider provideDeleters
     */
    public function testDelete(string $username, int $status): void
    {
        $answerCount = $this->findQuestion()->getAnswerCount();
        $id = $this->findAnswer(UserFixtures::USER2)->getId();

        $client = static::createClientAs($username);
        $client->request('GET', static::generatePath('core_qa_answer_delete', ['id' => $id]));

        self::assertSame($status, $client->getResponse()->getStatusCode());
        static::getEntityManager()->clear();
        if (302 === $status) {
            self::assertTrue($client->getResponse()->isRedirect(static::generatePath('core_qa_question_show', ['id' => $this->findQuestion()->getSluggedId()])));
            self::assertNull(static::getEntityManager()->getRepository(Answer::class)->find($id));
            self::assertSame($answerCount - 1, $this->findQuestion()->getAnswerCount());
        } else {
            self::assertNotNull(static::getEntityManager()->getRepository(Answer::class)->find($id));
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideDeleters(): iterable
    {
        yield 'author' => [UserFixtures::USER2, 302];
        yield 'author of the question' => [UserFixtures::USER, 404];
        yield 'admin' => [UserFixtures::ADMIN, 302];
    }

    /**
     * The deletion of the question takes back from the accounts what it and its answer count for
     * them, once: an unpublished question already took it back (#321).
     *
     * @dataProvider provideQuestionStates
     */
    public function testDeleteQuestionTakesBackTheCounters(bool $unpublished): void
    {
        $counters = $this->voteDownWithReason();
        if ($unpublished) {
            $this->unpublishQuestion();
        }

        $client = static::createClientAs($unpublished ? UserFixtures::USER : UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_question_delete', ['id' => self::QUESTION_ID]));

        self::assertSame(302, $client->getResponse()->getStatusCode());
        self::assertSame(self::takeBack($counters, self::QUESTION_COUNTERS), $this->getCounters());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideQuestionStates(): iterable
    {
        yield 'published' => [false];
        yield 'unpublished' => [true];
    }

    /**
     * Unpublishing the question takes back what its deletion would, the question moves to the
     * private ones of its author; publishing it again gives everything back.
     */
    public function testUnpublishAndPublishQuestion(): void
    {
        $counters = $this->voteDownWithReason();

        $this->unpublishQuestion();

        $expected = self::takeBack($counters, self::QUESTION_COUNTERS);
        ++$expected[UserFixtures::USER]['privateQuestion'];
        self::assertSame($expected, $this->getCounters());

        $this->publishQuestion();

        self::assertSame($counters, $this->getCounters());
    }

    /**
     * The same with a reply of "user" to the comment of the answer: it follows the question as
     * the comment does (#327).
     */
    public function testUnpublishAndPublishQuestionWithReply(): void
    {
        $this->voteDownWithReason();
        $this->replyToReason();
        $counters = $this->getCounters();

        $this->unpublishQuestion();

        $expected = self::takeBack($counters, self::QUESTION_COUNTERS);
        $expected = self::takeBack($expected, [UserFixtures::USER => ['comment' => 1, 'contribution' => 1]]);
        ++$expected[UserFixtures::USER]['privateQuestion'];
        self::assertSame($expected, $this->getCounters());

        $this->publishQuestion();

        self::assertSame($counters, $this->getCounters());
    }

    /**
     * The deletion of the answer takes back what it counts for the accounts, once: on a draft
     * question, its unpublication already did, and its publication gives back only what remains.
     *
     * @dataProvider provideQuestionStates
     */
    public function testDeleteAnswerTakesBackTheCounters(bool $unpublished): void
    {
        $counters = $this->voteDownWithReason();
        if ($unpublished) {
            $this->unpublishQuestion();
        }

        $client = static::createClientAs(UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_answer_delete', ['id' => $this->findAnswer(UserFixtures::USER2)->getId()]));
        self::assertSame(302, $client->getResponse()->getStatusCode());

        if ($unpublished) {
            $this->publishQuestion();
        }
        self::assertSame(self::takeBack($counters, self::ANSWER_COUNTERS), $this->getCounters());
    }

    /**
     * The same for a comment of the answer, deleted by its author.
     *
     * @dataProvider provideQuestionStates
     */
    public function testDeleteCommentOfAnswerTakesBackTheCounters(bool $unpublished): void
    {
        $counters = $this->voteDownWithReason();
        if ($unpublished) {
            $this->unpublishQuestion();
        }

        $comment = $this->findVote(UserFixtures::ADMIN, $this->findAnswer(UserFixtures::USER2)->getId())->getComment();
        $client = static::createClientAs(UserFixtures::ADMIN);
        static::xhr($client, 'GET', static::generatePath('core_comment_delete', ['id' => $comment->getId()]));
        self::assertSame(200, $client->getResponse()->getStatusCode());

        if ($unpublished) {
            $this->publishQuestion();
        }
        self::assertSame(self::takeBack($counters, [UserFixtures::ADMIN => ['comment' => 1, 'contribution' => 1]]), $this->getCounters());
    }

    /**
     * The same for a vote on the answer, deleted by its voter, on the published question:
     * testDeleteVoteOnDraftQuestion() for a draft.
     */
    public function testDeleteVoteOfAnswerTakesBackTheCounters(): void
    {
        $counters = $this->voteDownWithReason();

        $vote = $this->findVote(UserFixtures::USER, $this->findAnswer(UserFixtures::USER2)->getId());
        $client = static::createClientAs(UserFixtures::USER);
        static::xhr($client, 'GET', static::generatePath('core_vote_delete', ['id' => $vote->getId()]));
        self::assertSame(200, $client->getResponse()->getStatusCode());

        self::assertSame(self::takeBack($counters, [UserFixtures::USER => ['positiveVote' => 1]]), $this->getCounters());
    }

    /**
     * Nobody comments the answers of a draft question, neither its author nor the admins, who see
     * it, even by the form opened on the published question: as a private content.
     *
     * @dataProvider provideCommenters
     */
    public function testCommentOnDraftQuestion(string $username, bool $unpublished, int $status): void
    {
        $answerId = $this->findAnswer(UserFixtures::USER2)->getId();
        $parameters = ['entityType' => Answer::TYPE, 'entityId' => $answerId, 'parentId' => 0];
        $client = static::createClientAs($username);
        $crawler = static::xhr($client, 'GET', static::generatePath('core_comment_new', $parameters));
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $form = $crawler->filter(\sprintf('form[action="%s"]', static::generatePath('core_comment_create', $parameters)))->form();
        $form[\sprintf('ladb_comment_%d_%d_0[body]', Answer::TYPE, $answerId)] = 'Un hêtre étuvé bouge moins.';
        if ($unpublished) {
            $this->unpublishQuestion();
        }
        $expected = $this->getCounters();
        $commentCount = $this->countComments($answerId);

        static::xhr($client, 'GET', static::generatePath('core_comment_new', $parameters));
        self::assertSame($status, $client->getResponse()->getStatusCode());
        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());
        self::assertSame($status, $client->getResponse()->getStatusCode());

        if (200 === $status) {
            ++$expected[$username]['comment'];
            ++$expected[$username]['contribution'];
            ++$commentCount;
        }
        self::assertSame($expected, $this->getCounters());
        self::assertSame($commentCount, $this->countComments($answerId));
    }

    /**
     * "user2" comments its answer, "user" and "admin" see the draft.
     *
     * @return iterable<string, array{string, bool, int}>
     */
    public static function provideCommenters(): iterable
    {
        yield 'published' => [UserFixtures::USER2, false, 200];
        yield 'unpublished' => [UserFixtures::USER2, true, 404];
        yield 'unpublished, author of the question' => [UserFixtures::USER, true, 404];
        yield 'unpublished, admin' => [UserFixtures::ADMIN, true, 404];
    }

    /**
     * The same for a vote down, with its reason (a comment): nobody votes on the answers of a
     * draft question.
     *
     * @dataProvider provideVoters
     */
    public function testVoteOnDraftQuestion(string $voter, string $answerer, bool $unpublished, int $status): void
    {
        if (UserFixtures::ADMIN === $answerer) {
            $client = static::createClientAs(UserFixtures::ADMIN);
            $this->submitNewForm($client, 'Du chêne, mais pas en contact avec l\'eau.');
            self::assertSame(200, $client->getResponse()->getStatusCode());
        }
        $answerId = $this->findAnswer($answerer)->getId();
        $parameters = ['entityType' => Answer::TYPE, 'entityId' => $answerId, 'way' => 'down'];
        $client = static::createClientAs($voter);
        $crawler = static::xhr($client, 'GET', static::generatePath('core_vote_new', $parameters));
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $form = $crawler->filter('form')->form();
        $form['ladb_core_new_vote[body]'] = 'Le hêtre bouge beaucoup avec l\'humidité.';
        if ($unpublished) {
            $this->unpublishQuestion();
        }
        $expected = $this->getCounters();
        $commentCount = $this->countComments($answerId);

        static::xhr($client, 'GET', static::generatePath('core_vote_new', $parameters));
        self::assertSame($status, $client->getResponse()->getStatusCode());
        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());
        self::assertSame($status, $client->getResponse()->getStatusCode());

        if (200 === $status) {
            ++$expected[$voter]['comment'];
            ++$expected[$voter]['contribution'];
            ++$expected[$voter]['negativeVote'];
            ++$commentCount;
        }
        self::assertSame($expected, $this->getCounters());
        self::assertSame(200 === $status, null !== $this->findVote($voter, $answerId));
        self::assertSame($commentCount, $this->countComments($answerId));
    }

    /**
     * "user2" and "user" vote on an answer of "admin", "admin" on the one of "user2".
     *
     * @return iterable<string, array{string, string, bool, int}>
     */
    public static function provideVoters(): iterable
    {
        yield 'published' => [UserFixtures::USER2, UserFixtures::ADMIN, false, 200];
        yield 'unpublished' => [UserFixtures::USER2, UserFixtures::ADMIN, true, 404];
        yield 'unpublished, author of the question' => [UserFixtures::USER, UserFixtures::ADMIN, true, 404];
        yield 'unpublished, admin' => [UserFixtures::ADMIN, UserFixtures::USER2, true, 404];
    }

    /**
     * Nor removes its vote, even the author of the question, who sees its draft: as a like of a
     * private content.
     */
    public function testDeleteVoteOnDraftQuestion(): void
    {
        $voteId = $this->findVote(UserFixtures::USER, $this->findAnswer(UserFixtures::USER2)->getId())->getId();
        $this->unpublishQuestion();
        $counters = $this->getCounters();
        $voteScore = $this->findAnswer(UserFixtures::USER2)->getVoteScore();

        $client = static::createClientAs(UserFixtures::USER);
        static::xhr($client, 'GET', static::generatePath('core_vote_delete', ['id' => $voteId]));

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertSame($counters, $this->getCounters());
        self::assertNotNull(static::getEntityManager()->getRepository(Vote::class)->find($voteId));
        self::assertSame($voteScore, $this->findAnswer(UserFixtures::USER2)->getVoteScore());
    }

    /**
     * Turned into an offer, a draft question loses its answer: what the answer counted, its
     * unpublication already took back.
     */
    public function testConvertDraftQuestionToOfferKeepsTheCounters(): void
    {
        $this->voteDownWithReason();
        $this->unpublishQuestion();
        $counters = $this->getCounters();

        $client = static::createClientAs(UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_question_admin_converttooffer', ['id' => self::QUESTION_ID]));
        self::assertSame(302, $client->getResponse()->getStatusCode());

        $expected = $counters;
        --$expected[UserFixtures::USER]['privateQuestion'];
        self::assertSame($expected, $this->getCounters());
    }

    /**
     * The page of an answer is the one of its question, at the answer; hidden with a draft
     * question.
     */
    public function testShow(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();

        $client = static::createClient();
        $client->request('GET', static::generatePath('core_qa_answer_show', ['id' => $id]));

        self::assertTrue($client->getResponse()->isRedirect(static::generatePath('core_qa_question_show', ['id' => $this->findQuestion()->getSluggedId()]).'#_answer_'.$id));
    }

    public function testShowOfDraftQuestion(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();
        $client = static::createClientAs(UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_question_unpublish', ['id' => self::QUESTION_ID, 'rtu' => '/']));
        self::assertSame(302, $client->getResponse()->getStatusCode());

        $client = static::createClientAs(UserFixtures::USER2);
        $client->request('GET', static::generatePath('core_qa_answer_show', ['id' => $id]));

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    /**
     * The page of a draft question, for its author, does not offer to comment its answers.
     */
    public function testShowDraftQuestionOffersNoComment(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();
        $button = \sprintf('[data-ladb-new-container-selector="#ladb_comment_%d_%d_group"]', Answer::TYPE, $id);
        $client = static::createClientAs(UserFixtures::USER);
        $crawler = $client->request('GET', static::generatePath('core_qa_question_show', ['id' => $this->findQuestion()->getSluggedId()]));
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertNotCount(0, $crawler->filter($button));

        $this->unpublishQuestion();
        $client = static::createClientAs(UserFixtures::USER);
        $crawler = $client->request('GET', static::generatePath('core_qa_question_show', ['id' => $this->findQuestion()->getSluggedId()]));

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter($button));
    }

    /**
     * The answers, as the page of the question loads them again when the sorter changes.
     */
    public function testList(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();

        $client = static::createClient();
        $crawler = static::xhr($client, 'GET', static::generatePath('core_qa_answer_list', ['id' => self::QUESTION_ID]));

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('#ladb_answer_'.$id));
    }

    /**
     * Those of a draft question, for the ones who see it, as its page.
     *
     * @dataProvider provideDraftReaders
     */
    public function testListOfDraftQuestion(?string $username, int $status): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();
        $this->unpublishQuestion();

        $client = null === $username ? static::createClient() : static::createClientAs($username);
        $crawler = static::xhr($client, 'GET', static::generatePath('core_qa_answer_list', ['id' => self::QUESTION_ID]));

        self::assertSame($status, $client->getResponse()->getStatusCode());
        self::assertCount(200 === $status ? 1 : 0, $crawler->filter('#ladb_answer_'.$id));
    }

    /**
     * Gone for the others, the author of the answer included, as the page of the question.
     *
     * @return iterable<string, array{?string, int}>
     */
    public static function provideDraftReaders(): iterable
    {
        yield 'anonymous' => [null, 410];
        yield 'author of the answer' => [UserFixtures::USER2, 410];
        yield 'author of the question' => [UserFixtures::USER, 200];
        yield 'admin' => [UserFixtures::ADMIN, 200];
    }

    /**
     * The votes on its answers, with their reasons, the same.
     *
     * @dataProvider provideDraftReaders
     */
    public function testVoteListOfDraftQuestion(?string $username, int $status): void
    {
        $this->voteDownWithReason();
        $title = $this->findQuestion()->getTitle();
        $this->unpublishQuestion();

        foreach ([
            static::generatePath('core_vote_list_parent_entity', ['entityType' => Question::TYPE, 'entityId' => self::QUESTION_ID]),
            static::generatePath('core_vote_list_parent_entity_filter', ['entityType' => Question::TYPE, 'entityId' => self::QUESTION_ID, 'filter' => 'negative']),
            static::generatePath('core_vote_list_parent_entity_filter_page', ['entityType' => Question::TYPE, 'entityId' => self::QUESTION_ID, 'filter' => 'negative', 'page' => 1]),
        ] as $path) {
            $client = null === $username ? static::createClient() : static::createClientAs($username);
            $client->request('GET', $path);

            self::assertSame($status, $client->getResponse()->getStatusCode(), $path);
            if (200 === $status) {
                self::assertStringContainsString($title, $client->getResponse()->getContent(), $path);
            }
        }
    }

    /**
     * The address of a comment on an answer gives the one of its question: not to the ones who do
     * not see it.
     *
     * @dataProvider provideDraftReaders
     */
    public function testShowCommentOfDraftQuestion(?string $username, int $status): void
    {
        $this->voteDownWithReason();
        $commentId = $this->findVote(UserFixtures::ADMIN, $this->findAnswer(UserFixtures::USER2)->getId())->getComment()->getId();
        $this->unpublishQuestion();

        $client = null === $username ? static::createClient() : static::createClientAs($username);
        $client->request('GET', static::generatePath('core_comment_show', ['id' => $commentId]));

        if (200 === $status) {
            self::assertTrue($client->getResponse()->isRedirect());
            self::assertStringContainsString('/questions/'.self::QUESTION_ID.'-', $client->getResponse()->headers->get('Location'));
        } else {
            self::assertSame($status, $client->getResponse()->getStatusCode());
            self::assertNull($client->getResponse()->headers->get('Location'));
        }
    }

    /**
     * The tabs of a profile list what its account wrote under the questions of others: not under
     * a draft one, for anyone, as its counters. Each with what shows the question there.
     *
     * @dataProvider provideProfileTabs
     */
    public function testProfileTabsOfDraftQuestion(string $route, array $parameters, string $owner, string $shown): void
    {
        $this->voteDownWithReason();
        $shown = '' === $shown ? $this->findQuestion()->getTitle() : $shown;
        $path = static::generatePath($route, ['username' => $owner] + $parameters);

        $client = static::createClient();
        $client->request('GET', $path);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString($shown, $client->getResponse()->getContent());

        $this->unpublishQuestion();

        foreach ([null, $owner, UserFixtures::USER, UserFixtures::ADMIN] as $username) {
            $client = null === $username ? static::createClient() : static::createClientAs($username);
            $client->request('GET', $path);

            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertStringNotContainsString($shown, $client->getResponse()->getContent(), $username ?? 'anonymous');
        }
    }

    /**
     * The route of the tab, its parameters, the account of the profile, and what it shows: the
     * title of the question ('') or the text of the comment.
     *
     * @return iterable<string, array{string, array<string, string>, string, string}>
     */
    public static function provideProfileTabs(): iterable
    {
        yield 'answers' => ['core_user_show_answers', [], UserFixtures::USER2, ''];
        yield 'comments' => ['core_user_show_comments', [], UserFixtures::ADMIN, 'Le hêtre bouge'];
        yield 'positive votes' => ['core_user_show_votes', [], UserFixtures::USER, ''];
        yield 'negative votes' => ['core_user_show_votes_filter', ['filter' => 'negative'], UserFixtures::ADMIN, ''];
    }

    /**
     * @dataProvider provideBestAnswerChoosers
     */
    public function testBestAnswer(string $username, int $status): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);

        $client = static::createClientAs($username);
        $client->request('GET', static::generatePath('core_qa_answer_best_create', ['id' => $answer->getId()]));

        self::assertSame($status, $client->getResponse()->getStatusCode());
        $bestAnswer = $this->findQuestion()->getBestAnswer();
        if (302 === $status) {
            self::assertTrue($client->getResponse()->isRedirect(static::generatePath('core_qa_answer_show', ['id' => $answer->getId()])));
            self::assertSame($answer->getId(), $bestAnswer->getId());
        } else {
            self::assertNull($bestAnswer);
        }
    }

    /**
     * The author of the question and the admins, not the one of the answer.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function provideBestAnswerChoosers(): iterable
    {
        yield 'author of the question' => [UserFixtures::USER, 302];
        yield 'author of the answer' => [UserFixtures::USER2, 404];
        yield 'admin' => [UserFixtures::ADMIN, 302];
    }

    public function testBestAnswerDelete(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();
        $client = static::createClientAs(UserFixtures::USER);
        $client->request('GET', static::generatePath('core_qa_answer_best_create', ['id' => $id]));
        self::assertNotNull($this->findQuestion()->getBestAnswer());

        $client = static::createClientAs(UserFixtures::USER);
        $client->request('GET', static::generatePath('core_qa_answer_best_delete', ['id' => $id]));

        self::assertSame(302, $client->getResponse()->getStatusCode());
        self::assertNull($this->findQuestion()->getBestAnswer());
    }

    /**
     * An answer with a negative score cannot be the best one.
     */
    public function testBestAnswerNegative(): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);
        $answer->incrementVoteScore(-2);
        static::getEntityManager()->flush();

        $client = static::createClientAs(UserFixtures::USER);
        $client->request('GET', static::generatePath('core_qa_answer_best_create', ['id' => $answer->getId()]));

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertNull($this->findQuestion()->getBestAnswer());
    }

    public function testVoteUp(): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);
        [$voteScore, $positiveVoteScore] = [$answer->getVoteScore(), $answer->getPositiveVoteScore()];

        $client = static::createClientAs(UserFixtures::ADMIN);
        $this->vote($client, $answer->getId(), 'up');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $answer = $this->findAnswer(UserFixtures::USER2);
        self::assertSame($voteScore + 1, $answer->getVoteScore());
        self::assertSame($positiveVoteScore + 1, $answer->getPositiveVoteScore());
        self::assertNotNull($this->findVote(UserFixtures::ADMIN, $answer->getId()));
    }

    /**
     * A down vote needs a reason, which becomes a comment on the answer.
     */
    public function testVoteDown(): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);
        $voteScore = $answer->getVoteScore();

        $client = static::createClientAs(UserFixtures::ADMIN);
        $this->vote($client, $answer->getId(), 'down', 'Le hêtre bouge beaucoup avec l\'humidité.');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame($voteScore - 1, $this->findAnswer(UserFixtures::USER2)->getVoteScore());
        $vote = $this->findVote(UserFixtures::ADMIN, $answer->getId());
        self::assertSame(-1, $vote->getScore());
        self::assertSame('Le hêtre bouge beaucoup avec l\'humidité.', $vote->getComment()->getBody());
    }

    public function testVoteDownWithoutReason(): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);

        $client = static::createClientAs(UserFixtures::ADMIN);
        $this->vote($client, $answer->getId(), 'down');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertNull($this->findVote(UserFixtures::ADMIN, $answer->getId()));
    }

    /**
     * "user" turns its up vote into a down one, the answer becomes negative.
     */
    public function testVoteChange(): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);
        $voteScore = $answer->getVoteScore();

        $client = static::createClientAs(UserFixtures::USER);
        $this->vote($client, $answer->getId(), 'down', 'Finalement, le hêtre a fendu.');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame($voteScore - 2, $this->findAnswer(UserFixtures::USER2)->getVoteScore());
        self::assertSame(-1, $this->findVote(UserFixtures::USER, $answer->getId())->getScore());
        self::assertSame(1, $this->findQuestion()->getNegativeAnswerCount());
    }

    public function testVoteTwice(): void
    {
        $client = static::createClientAs(UserFixtures::USER);
        $this->vote($client, $this->findAnswer(UserFixtures::USER2)->getId(), 'up');

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testVoteForOneself(): void
    {
        $parameters = ['entityType' => Answer::TYPE, 'entityId' => $this->findAnswer(UserFixtures::USER2)->getId(), 'way' => 'up'];

        $client = static::createClientAs(UserFixtures::USER2);
        static::xhr($client, 'GET', static::generatePath('core_vote_new', $parameters));
        self::assertSame(404, $client->getResponse()->getStatusCode());

        $client = static::createClientAs(UserFixtures::USER2);
        static::xhr($client, 'POST', static::generatePath('core_vote_create', $parameters));
        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    /**
     * @dataProvider provideVoteDeleters
     */
    public function testVoteDelete(string $username, int $status): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);
        $voteScore = $answer->getVoteScore();
        $vote = $this->findVote(UserFixtures::USER, $answer->getId());

        $client = static::createClientAs($username);
        static::xhr($client, 'GET', static::generatePath('core_vote_delete', ['id' => $vote->getId()]));

        self::assertSame($status, $client->getResponse()->getStatusCode());
        self::assertSame(200 === $status ? $voteScore - 1 : $voteScore, $this->findAnswer(UserFixtures::USER2)->getVoteScore());
    }

    /**
     * Only the voter, even the admins cannot.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function provideVoteDeleters(): iterable
    {
        yield 'voter' => [UserFixtures::USER, 200];
        yield 'admin' => [UserFixtures::ADMIN, 404];
    }

    /**
     * An admin turns an answer into a comment on the question.
     */
    public function testConvertToComment(): void
    {
        $answer = $this->findAnswer(UserFixtures::USER2);
        $id = $answer->getId();
        $body = $answer->getBodyBlocks()->first()->getBody();

        $client = static::createClientAs(UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_answer_admin_converttocomment', ['id' => $id]));

        self::assertSame(302, $client->getResponse()->getStatusCode());
        static::getEntityManager()->clear();
        self::assertNull(static::getEntityManager()->getRepository(Answer::class)->find($id));
        $comment = static::getEntityManager()->getRepository(Comment::class)->findOneBy(['entityType' => Question::TYPE, 'entityId' => self::QUESTION_ID], ['id' => 'DESC']);
        self::assertSame(UserFixtures::USER2, $comment->getUser()->getUsername());
        self::assertStringContainsString($body, $comment->getBody());
    }

    public function testConvertToCommentAsAuthor(): void
    {
        $id = $this->findAnswer(UserFixtures::USER2)->getId();

        $client = static::createClientAs(UserFixtures::USER2);
        $client->request('GET', static::generatePath('core_qa_answer_admin_converttocomment', ['id' => $id]));

        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertNotNull($this->findAnswer(UserFixtures::USER2));
    }

    private function submitNewForm(KernelBrowser $client, string $body): void
    {
        $form = $this->getNewForm($client);
        $form['ladb_qa_answer[bodyBlocks][0][body]'] = $body;

        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());
    }

    private function getNewForm(KernelBrowser $client): Form
    {
        $crawler = static::xhr($client, 'GET', static::generatePath('core_qa_answer_new', ['id' => self::QUESTION_ID]));
        self::assertSame(200, $client->getResponse()->getStatusCode());

        return $crawler->filter(\sprintf('form[action="%s"]', static::generatePath('core_qa_answer_create', ['id' => self::QUESTION_ID])))->form();
    }

    private function getEditForm(KernelBrowser $client, int $id): Form
    {
        $crawler = static::xhr($client, 'GET', static::generatePath('core_qa_answer_edit', ['id' => $id]));
        self::assertSame(200, $client->getResponse()->getStatusCode());

        return $crawler->filter(\sprintf('form[action="%s"]', static::generatePath('core_qa_answer_update', ['id' => $id])))->form();
    }

    /**
     * Votes as the dialog of the vote widget does: its form, then its submission.
     */
    private function vote(KernelBrowser $client, int $answerId, string $way, string $reason = ''): void
    {
        $crawler = static::xhr($client, 'GET', static::generatePath('core_vote_new', ['entityType' => Answer::TYPE, 'entityId' => $answerId, 'way' => $way]));
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $form = $crawler->filter('form')->form();
        $form['ladb_core_new_vote[body]'] = $reason;

        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());
    }

    /**
     * "admin" votes the answer down, with a reason: a comment on the answer.
     *
     * @return array<string, array<string, int>> The counters of the accounts, then
     */
    private function voteDownWithReason(): array
    {
        $client = static::createClientAs(UserFixtures::ADMIN);
        $this->vote($client, $this->findAnswer(UserFixtures::USER2)->getId(), 'down', 'Le hêtre bouge beaucoup avec l\'humidité.');
        self::assertSame(200, $client->getResponse()->getStatusCode());

        return $this->getCounters();
    }

    /**
     * "user" replies to the reason of the down vote of "admin" (voteDownWithReason()).
     */
    private function replyToReason(): void
    {
        $answerId = $this->findAnswer(UserFixtures::USER2)->getId();
        $parentId = $this->findVote(UserFixtures::ADMIN, $answerId)->getComment()->getId();
        $parameters = ['entityType' => Answer::TYPE, 'entityId' => $answerId, 'parentId' => $parentId];
        $client = static::createClientAs(UserFixtures::USER);
        $crawler = static::xhr($client, 'GET', static::generatePath('core_comment_new', $parameters));
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $form = $crawler->filter(\sprintf('form[action="%s"]', static::generatePath('core_comment_create', $parameters)))->form();
        $form[\sprintf('ladb_comment_%d_%d_%d[body]', Answer::TYPE, $answerId, $parentId)] = 'Un hêtre étuvé bouge moins.';

        static::xhr($client, 'POST', $form->getUri(), $form->getPhpValues());
        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    private function unpublishQuestion(): void
    {
        $client = static::createClientAs(UserFixtures::ADMIN);
        $client->request('GET', static::generatePath('core_qa_question_unpublish', ['id' => self::QUESTION_ID, 'rtu' => '/']));
        self::assertSame(302, $client->getResponse()->getStatusCode());
    }

    private function publishQuestion(): void
    {
        $client = static::createClientAs(UserFixtures::USER);
        $client->request('GET', static::generatePath('core_qa_question_publish', ['id' => self::QUESTION_ID]));
        self::assertSame(302, $client->getResponse()->getStatusCode());
    }

    /**
     * The counters of the accounts that the question, its answer and their interactions change.
     *
     * @return array<string, array<string, int>>
     */
    private function getCounters(): array
    {
        static::getEntityManager()->clear();
        $counters = [];
        foreach ([UserFixtures::ADMIN, UserFixtures::USER, UserFixtures::USER2] as $username) {
            $meta = static::findUser($username)->getMeta();
            $counters[$username] = [
                'answer' => $meta->getAnswerCount(),
                'comment' => $meta->getCommentCount(),
                'contribution' => $meta->getContributionCount(),
                'negativeVote' => $meta->getNegativeVoteCount(),
                'positiveVote' => $meta->getPositiveVoteCount(),
                'privateQuestion' => $meta->getPrivateQuestionCount(),
                'publicQuestion' => $meta->getPublicQuestionCount(),
                'recievedLike' => $meta->getRecievedLikeCount(),
                'sentLike' => $meta->getSentLikeCount(),
            ];
        }

        return $counters;
    }

    /**
     * @param array<string, array<string, int>> $counters
     * @param array<string, array<string, int>> $counts   What to take back, by account and counter
     *
     * @return array<string, array<string, int>>
     */
    private static function takeBack(array $counters, array $counts): array
    {
        foreach ($counts as $username => $userCounts) {
            foreach ($userCounts as $counter => $count) {
                $counters[$username][$counter] -= $count;
            }
        }

        return $counters;
    }

    private function findQuestion(): Question
    {
        return static::getEntityManager()->getRepository(Question::class)->find(self::QUESTION_ID);
    }

    private function findAnswer(string $username): ?Answer
    {
        return static::getEntityManager()->getRepository(Answer::class)->findOneBy(['question' => self::QUESTION_ID, 'user' => static::findUser($username)]);
    }

    private function findVote(string $username, int $answerId): ?Vote
    {
        return static::getEntityManager()->getRepository(Vote::class)->findOneBy(['entityType' => Answer::TYPE, 'entityId' => $answerId, 'user' => static::findUser($username)]);
    }

    private function countComments(int $answerId): int
    {
        return static::getEntityManager()->getRepository(Comment::class)->count(['entityType' => Answer::TYPE, 'entityId' => $answerId]);
    }
}
