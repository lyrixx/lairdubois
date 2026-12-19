<?php

namespace Ladb\CoreBundle\Controller;

use Ladb\CoreBundle\Entity\Core\Member;
use Ladb\CoreBundle\Manager\Core\WitnessManager;
use Ladb\CoreBundle\Model\AuthoredInterface;
use Ladb\CoreBundle\Model\ChildInterface;
use Ladb\CoreBundle\Model\DraftableInterface;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Model\PublicationInterface;
use Ladb\CoreBundle\Model\RepublishableInterface;
use Ladb\CoreBundle\Model\TypableInterface;
use Ladb\CoreBundle\Model\WatchableChildInterface;
use Ladb\CoreBundle\Utils\TypableUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;
use Symfony\Contracts\Service\Attribute\Required;

trait PublicationControllerTrait {

	use UserControllerTrait;

	private $witnessManager;

	#[Required]
	public function setWitnessManager(WitnessManager $witnessManager) {
		$this->witnessManager = $witnessManager;
	}

	// Permissions /////

	protected function getPermissionContext(PublicationInterface $publication) {

		$isGrantedUser = $this->isGranted('ROLE_USER');
		$isGrantedAdmin = $this->isGranted('ROLE_ADMIN');
		$isOwner = $publication instanceof AuthoredInterface && $publication->getUser() == $this->getUser();
		$isOwnerMember = $isGrantedUser && $publication instanceof AuthoredInterface && $this->om->getRepository(Member::class)->existsByTeamAndUser($publication->getUser(), $this->getUser());
		$isGrantedOwner = $isOwner || $isOwnerMember;
		$isPublic = $publication instanceof HiddableInterface && $publication->getIsPublic() || !($publication instanceof HiddableInterface);

		return array(
			'isGrantedUser'  => $isGrantedUser,
			'isGrantedAdmin' => $isGrantedAdmin,
			'isGrantedOwner' => $isGrantedOwner,
			'isOwner'        => $isOwner,
			'isOwnerMember'  => $isOwnerMember,

			'editable'      => $publication instanceof AuthoredInterface && ($isGrantedAdmin || $isOwner || $isOwnerMember),
			'publishable'   => ($isGrantedAdmin || $isOwner || $isOwnerMember) && !$isPublic,
			'unpublishable' => $isGrantedAdmin && $isPublic,
			'deletable'     => $isGrantedAdmin || (($isOwner || $isOwnerMember) && (!$isPublic || $publication instanceof RepublishableInterface)),
			'chownable'     => $publication instanceof AuthoredInterface && ($isGrantedAdmin || $isOwner || $isOwnerMember),
			'likable'       => !$isOwner,
		);
	}

	// Data /////

	protected function retrieveOwner(Request $request) {

		// Try to get owner user from parameters and returns it if it exists (and if it's a team) else return session user
		// In the query of new, chown and the picture upload, in the body of create (hidden field of the form)
		$username = $request->query->get('owner') ?? $request->request->get('owner');
		if (!is_null($username)) {
			$user = $this->retrieveUserByUsername($username);
			if (!is_null($user) && !$this->isGranted('ROLE_ADMIN')) {

				if ($user->getIsTeam()) {

					// Only members allowed
					$memberRepository = $this->om->getRepository(Member::class);
					if (!$memberRepository->existsByTeamAndUser($user, $this->getUser())) {
						throw $this->createNotFoundException('Access denied');
					}

				} else if ($user != $this->getUser()) {
					throw $this->createNotFoundException('Access denied');
				}

			}
			return $user;
		}

		// Return session user
		return $this->getUser();
	}

	protected function retrievePublication($id, $className) {
		$publicationRepository = $this->om->getRepository($className);
		$publication = $publicationRepository->findOneById(intval($id));
		if (is_null($publication)) {
			throw $this->createNotFoundException('Unable to find '.$className.' entity (id='.$id.').');
		}
		return $publication;
	}

	// Asserts /////

	protected function assertAdminGranted($context = '') {
		if (!$this->isGranted('ROLE_ADMIN')) {
			throw $this->createNotFoundException('Not allowed ('.$context.')');
		}
	}

	protected function assertWriteAccessGranted(PublicationInterface $publication, $context = '', $checkWitness = false) {

		if ($this->isGranted('ROLE_ADMIN')) {
			$allowed = true;
		} else if ($publication->getUser()->getIsTeam() && !is_null($this->getUser())) {

			// Only members allowed
			$memberRepository = $this->om->getRepository(Member::class);
			$allowed = $memberRepository->existsByTeamAndUser($publication->getUser(), $this->getUser());

		} else {
			$allowed = $publication->getUser() == $this->getUser();
		}

		if (!$allowed) {
			if ($checkWitness) {
				if ($response = $this->witnessManager->checkResponse($publication->getType(), $publication->getId())) {
					return $response;	// TODO
				}
			}
			throw $this->createNotFoundException('Not allowed ('.$context.')');
		}

		return true;
	}

	protected function assertEditabable(PublicationInterface $publication, $context = '') {
		$this->assertWriteAccessGranted($publication, $context);
	}

	protected function assertLockUnlockable(PublicationInterface $publication, $lock, $context = '') {
		$this->assertAdminGranted($context);
		if ($publication->getIsLocked() === $lock) {
			throw $this->createNotFoundException('Already '.($lock ? '' : 'un').'locked ('.$context.')');
		}
	}

	protected function assertPublishable(PublicationInterface $publication, $maxPublishCount = 0, $context = '') {
		$this->assertWriteAccessGranted($publication, $context);
		if (!$this->getUser()->getEmailConfirmed()) {
			throw $this->createNotFoundException('Not emailConfirmed ('.$context.')');
		}
		if ($publication instanceof DraftableInterface && $publication->getIsDraft() === false) {
			throw $this->createNotFoundException('Already published ('.$context.')');
		}
		if (!($publication instanceof DraftableInterface) && $publication instanceof HiddableInterface && $publication->getIsPublic()) {
			throw $this->createNotFoundException('Already published ('.$context.')');
		}
		if ($publication->getIsLocked() === true) {
			throw $this->createNotFoundException('Locked ('.$context.')');
		}
		if ($publication instanceof RepublishableInterface && $maxPublishCount > 0 && $publication->getPublishCount() >= $maxPublishCount) {
			throw $this->createNotFoundException('Max publish count reached ('.$context.')');
		}
		if ($publication instanceof ChildInterface && $publication->getParentEntity() instanceof PublicationInterface) {
			$parentPublication = $publication->getParentEntity();
			if ($parentPublication->getIsLocked() === true) {
				throw $this->createNotFoundException('Locked ('.$context.')');
			}
			if ($parentPublication instanceof RepublishableInterface && $maxPublishCount > 0 && $parentPublication->getPublishCount() >= $maxPublishCount) {
				throw $this->createNotFoundException('Max publish count reached ('.$context.')');
			}
		}
	}

	protected function assertUnpublishable(PublicationInterface $publication, $ownerAllowed = false, $context = '') {
		if (!$ownerAllowed) {
			$this->assertAdminGranted($context);
		}
		if ($publication instanceof DraftableInterface && $publication->getIsDraft() === true) {
			throw $this->createNotFoundException('Already draft ('.$context.')');
		}
		if (!($publication instanceof DraftableInterface) && $publication instanceof HiddableInterface && !$publication->getIsPublic()) {
			throw $this->createNotFoundException('Already private ('.$context.')');
		}
	}

	protected function assertDeletable(PublicationInterface $publication, $ownerAllowed = false, $context = '') {
		if (!$this->isGranted('ROLE_ADMIN')) {

			$isGrantedUser = $this->isGranted('ROLE_USER');
			$isOwner = $publication instanceof AuthoredInterface && $publication->getUser() == $this->getUser();
			$isOwnerMember = $isGrantedUser && $publication instanceof AuthoredInterface && $this->om->getRepository(Member::class)->existsByTeamAndUser($publication->getUser(), $this->getUser());
			$isGrantedOwner = $isOwner || $isOwnerMember;

			if (!(($publication instanceof HiddableInterface && $publication->getIsPrivate() === true || $ownerAllowed) && $isGrantedOwner)) {
				throw $this->createNotFoundException('Not allowed ('.$context.')');
			}

		}
	}

	protected function assertChownable(PublicationInterface $publication, $context = '') {
		$this->assertWriteAccessGranted($publication, $context);
	}

	protected function assertShowable(PublicationInterface $publication, $publicly = false, $context = '') {
		// Without draft (workflows, collections), a private publication is an unpublished one
		if ($publication instanceof DraftableInterface && $publication->getIsDraft() === true || !($publication instanceof DraftableInterface) && $publication instanceof HiddableInterface && !$publication->getIsPublic()) {
			if ($publicly) {
				throw $this->createNotFoundException('Not allowed ('.$context.')');
			}
			$this->assertWriteAccessGranted($publication, $context, true);
		}
	}

	/**
	 * What surrounds a content of any type (its watches, likes, votes, collections, joins, one of its comments) is seen
	 * by the ones who see its page: the one of its parent for a child (the question of an answer).
	 */
	protected function assertTypableShowable(TypableInterface $typable, $context = '') {
		if ($typable instanceof WatchableChildInterface) {
			$typable = $this->om->getRepository(TypableUtils::getClassNameByType($typable->getParentEntityType()))->findOneById($typable->getParentEntityId());
		}
		if ($typable instanceof PublicationInterface) {
			$this->assertShowable($typable, false, $context);
		}
	}

	// Filters /////

	protected function pushGlobalVisibilityFilter(&$filters, $includePrivates = false, $includeTeamsPrivates = false) {

		$user = $this->getUser();
		$publicVisibilityFilter = new \Elastica\Query\Range('visibility', array( 'gte' => HiddableInterface::VISIBILITY_PUBLIC ));
		if (!is_null($user) && $includePrivates) {

			$filter = new \Elastica\Query\BoolQuery();
			$filter->addShould(
				$publicVisibilityFilter
			);
			$filter->addShould(
				(new \Elastica\Query\BoolQuery())
					->addFilter(new \Elastica\Query\MatchPhrase('user.username', $user->getUsername()))
					->addFilter(new \Elastica\Query\Range('visibility', array( 'gte' => HiddableInterface::VISIBILITY_PRIVATE )))
			);

			if ($includeTeamsPrivates && $this->getUser()->getMeta()->getTeamCount() > 0) {

				$memberRepository = $this->om->getRepository(Member::CLASS_NAME);
				$members = $memberRepository->findPaginedByUser($this->getUser(), 0, 20);

				foreach ($members as $member) {
					$filter->addShould(
						(new \Elastica\Query\BoolQuery())
							->addFilter(new \Elastica\Query\MatchPhrase('user.username', $member->getTeam()->getUsername()))
							->addFilter(new \Elastica\Query\Range('visibility', array( 'gte' => HiddableInterface::VISIBILITY_PRIVATE )))
					);
				}

			}

		} else {
			$filter = $publicVisibilityFilter;
		}
		$filters[] = $filter;

	}

}