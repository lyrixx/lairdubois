<?php

namespace Ladb\CoreBundle\Utils;

use Doctrine\Persistence\ManagerRegistry;
use Ladb\CoreBundle\Entity\Core\Like;
use Ladb\CoreBundle\Model\DraftableInterface;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Model\LikableInterface;
use Ladb\CoreBundle\Model\AuthoredInterface;
use Ladb\CoreBundle\Model\ViewableInterface;
use Ladb\CoreBundle\Entity\Core\User;

class LikableUtils {

	const NAME = 'ladb_core.likable_utils';

	private $activityUtils;
	private $doctrine;
	private $typableUtils;

	public function __construct(ActivityUtils $activityUtils, ManagerRegistry $doctrine, TypableUtils $typableUtils) {
		$this->activityUtils = $activityUtils;
		$this->doctrine = $doctrine;
		$this->typableUtils = $typableUtils;
	}

	/////

	public function deleteLikes(LikableInterface $likable, $flush = true) {
		$om = $this->doctrine->getManager();
		$likeRepository = $om->getRepository(Like::CLASS_NAME);

		$likes = $likeRepository->findByEntityTypeAndEntityId($likable->getType(), $likable->getId());
		foreach ($likes as $like) {
			// Update users like counts
			if ($this->_isCounted($likable)) {
				$like->getUser()->getMeta()->incrementSentLikeCount(-1);
				if ($likable instanceof AuthoredInterface) {
					$likable->getUser()->getMeta()->incrementRecievedLikeCount(-1);
				}
			}
			$this->activityUtils->deleteActivitiesByLike($like);
			$om->remove($like);
		}
		if ($flush) {
			$om->flush();
		}
	}

	public function deleteLikesByUser(User $user, $flush = true) {
		$om = $this->doctrine->getManager();
		$likeRepository = $om->getRepository(Like::CLASS_NAME);

		$likes = $likeRepository->findByUser($user);
		foreach ($likes as $like) {
			$likable = $this->typableUtils->findTypable($like->getEntityType(), $like->getEntityId());
			// Update users like counts
			if ($this->_isCounted($likable)) {
				$like->getUser()->getMeta()->incrementSentLikeCount(-1);
				if ($likable instanceof AuthoredInterface) {
					$likable->getUser()->getMeta()->incrementRecievedLikeCount(-1);
				}
			}
			$this->activityUtils->deleteActivitiesByLike($like);
			$om->remove($like);
		}
		if ($flush) {
			$om->flush();
		}
	}

	public function incrementUsersLikeCount(LikableInterface $likable, $by = 1, $flush = true) {
		$om = $this->doctrine->getManager();
		$likeRepository = $om->getRepository(Like::CLASS_NAME);

		$likes = $likeRepository->findByEntityTypeAndEntityId($likable->getType(), $likable->getId());
		foreach ($likes as $like) {
			$like->getUser()->getMeta()->incrementSentLikeCount($by);
			if ($likable instanceof AuthoredInterface) {
				$likable->getUser()->getMeta()->incrementRecievedLikeCount($by);
			}
		}
		if ($flush) {
			$om->flush();
		}
	}

	/////

	public function getLikeContext(LikableInterface $likable, ?User $user = null) {
		$om = $this->doctrine->getManager();
		$likeRepository = $om->getRepository(Like::CLASS_NAME);

		$like = null;
		if (!is_null($user)) {
			$like = $likeRepository->findOneByEntityTypeAndEntityIdAndUser($likable->getType(), $likable->getId(), $user);
		}
		return array(
			'id'         => is_null($like) ? null : $like->getId(),
			'entityType' => $likable->getType(),
			'entityId'   => $likable->getId(),
			'isLikable'  => $likable instanceof HiddableInterface ? $likable->getIsPublic() : true,
		);
	}

	/////

	public function transferLikes(LikableInterface $likableSrc, LikableInterface $likableDest, $flush = true) {
		$om = $this->doctrine->getManager();
		$likeRepository = $om->getRepository(Like::CLASS_NAME);

		// Retrieve likes
		$likes = $likeRepository->findByEntityTypeAndEntityId($likableSrc->getType(), $likableSrc->getId());

		// Transfer likes
		foreach ($likes as $like) {
			$like->setEntityType($likableDest->getType());
			$like->setEntityId($likableDest->getId());
		}

		// Update counters
		$likableDest->incrementLikeCount($likableSrc->getLikeCount());
		$likableSrc->setLikeCount(0);

		if ($flush) {
			$om->flush();
		}
	}

	/**
	 * Whether the likes count for their users and for the author of the likable: not the ones of a
	 * draft or of a private publication without draft (workflow, collection), that its publication
	 * counts and its unpublication takes back.
	 */
	private function _isCounted(LikableInterface $likable) {
		return $likable instanceof DraftableInterface ? !$likable->getIsDraft() : (!($likable instanceof HiddableInterface) || $likable->getIsPublic());
	}

}