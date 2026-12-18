<?php

namespace Ladb\CoreBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Ladb\CoreBundle\Entity\Collection\Collection;
use Ladb\CoreBundle\Entity\Core\Comment;
use Ladb\CoreBundle\Entity\Core\Feedback;
use Ladb\CoreBundle\Entity\Core\Review;
use Ladb\CoreBundle\Entity\Core\User;
use Ladb\CoreBundle\Entity\Core\UserMeta;
use Ladb\CoreBundle\Entity\Event\Event;
use Ladb\CoreBundle\Entity\Find\Find;
use Ladb\CoreBundle\Entity\Howto\Howto;
use Ladb\CoreBundle\Entity\Knowledge\AbstractKnowledge;
use Ladb\CoreBundle\Entity\Knowledge\School\Testimonial;
use Ladb\CoreBundle\Entity\Knowledge\Value\BaseValue;
use Ladb\CoreBundle\Entity\Offer\Offer;
use Ladb\CoreBundle\Entity\Promotion\Graphic;
use Ladb\CoreBundle\Entity\Qa\Answer;
use Ladb\CoreBundle\Entity\Qa\Question;
use Ladb\CoreBundle\Entity\Wonder\Creation;
use Ladb\CoreBundle\Entity\Wonder\Plan;
use Ladb\CoreBundle\Entity\Wonder\Workshop;
use Ladb\CoreBundle\Entity\Workflow\Workflow;
use Ladb\CoreBundle\Model\CommentableInterface;
use Ladb\CoreBundle\Model\DraftableInterface;
use Ladb\CoreBundle\Model\FeedbackableInterface;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Model\ReviewableInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The contribution counters of the accounts, counted from the tables as the site keeps them (the
 * increment*() of UserMeta): what is under a draft, a private workflow or collection, or a draft
 * question for its answers, does not count, nor what is left of a deleted content. In SQL, a
 * query by counter: the accounts are not loaded.
 */
#[AsCommand(name: 'ladb:generate:contributioncounters', description: 'Generate contribution counters')]
final class GenerateContributionCountersCommand extends Command {

	// The publications with a private_*_count and a public_*_count in UserMeta
	private const PUBLICATIONS = array(
		'collection' => Collection::class,
		'creation' => Creation::class,
		'event' => Event::class,
		'find' => Find::class,
		'graphic' => Graphic::class,
		'howto' => Howto::class,
		'offer' => Offer::class,
		'plan' => Plan::class,
		'question' => Question::class,
		'workflow' => Workflow::class,
		'workshop' => Workshop::class,
	);

	public function __construct(
		private readonly EntityManagerInterface $om,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->addOption('force', null, InputOption::VALUE_NONE, 'Force updating')
			->setHelp(<<<EOT
The <info>ladb:generate:contributioncounters</info> command computes the contribution counters of the accounts from the contents, as the site keeps them, and lists the ones that change. With <info>--force</info>, it writes them.
EOT
			);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {

		$forced = $input->getOption('force');
		$verbose = $input->getOption('verbose');

		$connection = $this->om->getConnection();
		$users = $this->table(User::class);
		$metas = $this->table(UserMeta::class);

		$changeCount = 0;
		foreach ($this->countedRows() as $counter => $rows) {

			$totals = 'SELECT user_id, COUNT(*) AS total FROM ('.implode(' UNION ALL ', $rows).') AS counted GROUP BY user_id';
			$changes = $connection->executeQuery(
				"SELECT m.id, u.username, m.{$counter} AS current, COALESCE(t.total, 0) AS expected ".
				"FROM {$users} u JOIN {$metas} m ON m.id = u.meta_id LEFT JOIN ({$totals}) AS t ON t.user_id = u.id ".
				"WHERE NOT (m.{$counter} <=> COALESCE(t.total, 0)) ORDER BY u.id"
			)->fetchAllAssociative();

			$output->writeln('<info>'.$counter.'</info> <comment>['.count($changes).' accounts]</comment>');
			if ($verbose) {
				foreach ($changes as $change) {
					$output->writeln(' - '.$change['username'].': '.($change['current'] ?? 'NULL').' → '.$change['expected']);
				}
			}

			if ($forced && $changes) {
				$connection->transactional(function () use ($connection, $metas, $counter, $changes): void {
					foreach ($changes as $change) {
						$connection->update($metas, array( $counter => $change['expected'] ), array( 'id' => $change['id'] ));
					}
				});
			}

			$changeCount += count($changes);
		}

		if ($forced) {
			$output->writeln('<info>'.$changeCount.' counters updated.</info>');
		} else {
			$output->writeln('<comment>'.$changeCount.' counters to update: run with --force to write them.</comment>');
		}

		return Command::SUCCESS;
	}

	/////

	/**
	 * The rows that each counter counts: SELECTs of the account of each row.
	 *
	 * @return array<string, list<string>> by column of UserMeta, sorted
	 */
	private function countedRows(): array {
		$rows = array(
			'answer_count' => array( $this->selectCounted(Answer::class) ),
			'comment_count' => $this->selectCountedOn(Comment::class, CommentableInterface::class, 'entity_type', 'entity_id'),
			'feedback_count' => $this->selectCountedOn(Feedback::class, FeedbackableInterface::class, 'entity_type', 'entity_id'),
			'proposal_count' => $this->selectCountedOn(BaseValue::class, AbstractKnowledge::class, 'parent_entity_type', 'parent_entity_id'),
			'review_count' => $this->selectCountedOn(Review::class, ReviewableInterface::class, 'entity_type', 'entity_id'),
			'testimonial_count' => array( $this->selectCounted(Testimonial::class) ),
		);
		foreach (self::PUBLICATIONS as $name => $class) {
			$isPrivate = $this->isPrivate($class, 'e');
			$rows['private_'.$name.'_count'] = array( "SELECT e.user_id FROM {$this->table($class)} e WHERE {$isPrivate}" );
			$rows['public_'.$name.'_count'] = array( "SELECT e.user_id FROM {$this->table($class)} e WHERE NOT ({$isPrivate})" );
		}

		$rows['contribution_count'] = array();
		foreach (UserMeta::CONTRIBUTION_COUNTERS as $counter) {
			if (!isset($rows[$counter])) {
				throw new \LogicException(sprintf('The contribution counter "%s" is not computed.', $counter));
			}
			$rows['contribution_count'] = array_merge($rows['contribution_count'], $rows[$counter]);
		}

		ksort($rows);

		return $rows;
	}

	/**
	 * The rows of $class that count.
	 *
	 * @param class-string $class
	 */
	private function selectCounted(string $class): string {
		[$joins, $isCounted] = $this->isCounted($class, 'e');
		return "SELECT e.user_id FROM {$this->table($class)} e{$joins} WHERE {$isCounted}";
	}

	/**
	 * The rows of $rowClass on a content that counts, one SELECT by class of content: each $type
	 * entity of the site, from its type and its id in the row.
	 *
	 * @param class-string $rowClass
	 * @param class-string $type
	 *
	 * @return list<string>
	 */
	private function selectCountedOn(string $rowClass, string $type, string $typeColumn, string $idColumn): array {
		$selects = array();
		foreach ($this->entityClasses($type) as $class) {
			if (!defined($class.'::TYPE')) {
				throw new \LogicException(sprintf('The entity "%s" has no TYPE.', $class));
			}
			$entityType = $class::TYPE;
			[$joins, $isCounted] = $this->isCounted($class, 'e');
			$selects[] = "SELECT r.user_id FROM {$this->table($rowClass)} r JOIN {$this->table($class)} e ON e.id = r.{$idColumn}{$joins} WHERE r.{$typeColumn} = {$entityType} AND {$isCounted}";
		}
		return $selects;
	}

	/**
	 * Whether what is on the content counts for its author. Keep in sync with
	 * CommentableUtils::_isCounted() and LikableUtils::_isCounted(): not a draft, nor a private
	 * publication without draft (workflow, collection), nor the answer of a draft question.
	 *
	 * @param class-string $class
	 *
	 * @return array{string, string} the joins it needs, and the condition
	 */
	private function isCounted(string $class, string $alias): array {
		if (is_a($class, Answer::class, true)) {
			[$joins, $isCounted] = $this->isCounted(Question::class, 'q');
			return array( " JOIN {$this->table(Question::class)} q ON q.id = {$alias}.question_id{$joins}", $isCounted );
		}
		if (is_a($class, DraftableInterface::class, true)) {
			return array( '', "{$alias}.is_draft = 0" );
		}
		if (is_a($class, HiddableInterface::class, true)) {
			return array( '', "{$alias}.visibility = ".HiddableInterface::VISIBILITY_PUBLIC );
		}
		return array( '', 'TRUE' );
	}

	/**
	 * Whether the publication counts in the private_*_count of its author, as the delete() of its
	 * manager tells: a draft, or a private publication without draft (workflow, collection).
	 *
	 * @param class-string $class
	 */
	private function isPrivate(string $class, string $alias): string {
		if (is_a($class, DraftableInterface::class, true)) {
			return "{$alias}.is_draft <> 0";
		}
		return "{$alias}.visibility = ".HiddableInterface::VISIBILITY_PRIVATE;
	}

	/**
	 * @param class-string $type
	 *
	 * @return list<class-string> the concrete entities that are $type, by name
	 */
	private function entityClasses(string $type): array {
		$classes = array();
		foreach ($this->om->getMetadataFactory()->getAllMetadata() as $metadata) {
			if (!$metadata->isMappedSuperclass && !$metadata->getReflectionClass()->isAbstract() && is_a($metadata->getName(), $type, true)) {
				$classes[] = $metadata->getName();
			}
		}
		sort($classes);
		return $classes;
	}

	/**
	 * @param class-string $class
	 */
	private function table(string $class): string {
		return $this->om->getClassMetadata($class)->getTableName();
	}

}
