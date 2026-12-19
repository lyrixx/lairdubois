<?php

namespace Ladb\CoreBundle\Controller\Core;

use Ladb\CoreBundle\Controller\AbstractController;
use Ladb\CoreBundle\Controller\PublicationControllerTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Bridge\Twig\Attribute\Template;
use Ladb\CoreBundle\Entity\Core\Join;
use Ladb\CoreBundle\Model\PublicationInterface;
use Ladb\CoreBundle\Model\WatchableInterface;
use Ladb\CoreBundle\Model\IndexableInterface;
use Ladb\CoreBundle\Model\JoinableInterface;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Event\PublicationEvent;
use Ladb\CoreBundle\Event\PublicationListener;
use Ladb\CoreBundle\Utils\WatchableUtils;
use Ladb\CoreBundle\Utils\SearchUtils;
use Ladb\CoreBundle\Utils\JoinableUtils;
use Ladb\CoreBundle\Utils\PaginatorUtils;
use Ladb\CoreBundle\Utils\ActivityUtils;
use Ladb\CoreBundle\Utils\TypableUtils;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Doctrine\ORM\EntityManagerInterface;

#[Route(path: '/joins')]
class JoinController extends AbstractController {

	use PublicationControllerTrait;

	private function _retrieveRelatedEntity($entityType, $entityId, TypableUtils $typableUtils) {
		try {
			$entity = $typableUtils->findTypable($entityType, $entityId);
		} catch (\Exception $e) {
			throw $this->createNotFoundException($e->getMessage());
		}
		if (!($entity instanceof JoinableInterface)) {
			throw $this->createNotFoundException('Entity must implements JoinableInterface.');
		}
		return $entity;
	}

	/////
	#[Route(path: '/{entityType}/{entityId}/create', requirements: ['entityType' => '\d+', 'entityId' => '\d+'], name: 'core_join_create')]
	#[Template('@LadbCore/Core/Join/create-xhr.html.twig')]
	public function createAction(Request $request, $entityType, $entityId, ActivityUtils $activityUtils, EventDispatcherInterface $dispatcher, JoinableUtils $joinableUtils, EntityManagerInterface $om, TypableUtils $typableUtils, WatchableUtils $watchableUtils) {

		$this->createLock('core_join_create', false, self::LOCK_TTL_CREATE_ACTION, false);

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($entityType, $entityId, $typableUtils);
		if (!($entity instanceof JoinableInterface)) {
			throw $this->createNotFoundException('Entity need to implements JoinableInterface.');
		} else if (!$entity->getIsJoinable()) {
			throw $this->createNotFoundException('Entity could not be joined.');
		}
		if ($entity instanceof HiddableInterface && !$entity->getIsPublic()) {
			throw $this->createNotFoundException('Hidden entity could not be joined.');
		}

		$joinRepository = $om->getRepository(Join::CLASS_NAME);

		if (!$joinRepository->existsByEntityTypeAndEntityIdAndUser($entityType, $entityId, $this->getUser())) {

			$entity->incrementJoinCount();

			// Prepare join

			$join = new Join();
			$join->setEntityType($entityType);
			$join->setEntityId($entityId);
			$join->setUser($this->getUser());

			$om->persist($join);

			// Create activity
			$activityUtils->createJoinActivity($join, false);

			if ($entity instanceof PublicationInterface) {

				// Set ChangedAt to now
				$entity->setChangedAt(new \DateTime());

				// Dispatch publication event
				$dispatcher->dispatch(new PublicationEvent($entity), PublicationListener::PUBLICATION_CHANGED);

			}

			// Auto watch
			if ($entity instanceof WatchableInterface) {
				$watchableUtils->autoCreateWatch($entity, $this->getUser());
			}

			$om->flush();

		}

		if (!$request->isXmlHttpRequest()) {

			// Return to
			$returnToUrl = $request->query->get('rtu');
			if (is_null($returnToUrl)) {
				$returnToUrl = $this->getRefererUrl($request);
			}

			return $this->redirect($returnToUrl);
		}

		return array(
			'joinContext' => $joinableUtils->getJoinContext($entity, $this->getUser()),
		);
	}

	#[Route(path: '/{id}/delete', requirements: ['id' => '\d+'], name: 'core_join_delete')]
	#[Template('@LadbCore/Core/Join/delete-xhr.html.twig')]
	public function deleteAction(Request $request, $id, ActivityUtils $activityUtils, JoinableUtils $joinableUtils, EntityManagerInterface $om, SearchUtils $searchUtils, TypableUtils $typableUtils) {
		$joinRepository = $om->getRepository(Join::CLASS_NAME);

		$join = $joinRepository->findOneById($id);
		if (is_null($join)) {
			throw $this->createNotFoundException('Unable to find Join entity (id='.$id.').');
		}
		if ($join->getUser()->getId() != $this->getUser()->getId()) {
			throw $this->createNotFoundException('Not allowed (core_join_delete)');
		}

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($join->getEntityType(), $join->getEntityId(), $typableUtils);
		if ($entity instanceof HiddableInterface && !$entity->getIsPublic()) {
			throw $this->createNotFoundException('Hidden entity could not be unjoind.');
		}

		// Update related entity
		$entity->incrementJoinCount(-1);

		// Delete activities
		$activityUtils->deleteActivitiesByJoin($join, false);

		// Delete join
		$om->remove($join);
		$om->flush();

		// Update index
		if ($entity instanceof IndexableInterface) {
			$searchUtils->replaceEntityInIndex($entity);
		}

		if (!$request->isXmlHttpRequest()) {

			// Return to (use referer because the user is already logged)
			$returnToUrl = $this->getRefererUrl($request);

			return $this->redirect($returnToUrl);
		}

		return array(
			'joinContext' => $joinableUtils->getJoinContext($entity, $this->getUser()),
		);
	}

	#[Route(path: '/{entityType}/{entityId}', requirements: ['entityType' => '\d+', 'entityId' => '\d+'], name: 'core_join_list_byentity')]
	#[Route(path: '/{entityType}/{entityId}/{page}', requirements: ['entityType' => '\d+', 'entityId' => '\d+', 'page' => '\d+'], name: 'core_join_list_byentity_page')]
	#[Template('@LadbCore/Core/Join/list-byentity.html.twig')]
	public function listByEntityAction(Request $request, $entityType, $entityId, EntityManagerInterface $om, PaginatorUtils $paginatorUtils, TypableUtils $typableUtils, $page = 0) {
		$joinRepository = $om->getRepository(Join::CLASS_NAME);

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($entityType, $entityId, $typableUtils);
		$this->assertTypableShowable($entity, 'core_join_list_byentity');

		// Retrive joins

		$offset = $paginatorUtils->computePaginatorOffset($page);
		$limit = $paginatorUtils->computePaginatorLimit($page);
		$paginator = $joinRepository->findPaginedByEntityTypeAndEntityIdJoinedOnUser($entityType, $entityId, $offset, $limit);
		$pageUrls = $paginatorUtils->generatePrevAndNextPageUrl('core_join_list_byentity_page', array( 'entityType' => $entityType, 'entityId' => $entityId ), $page, $paginator->count());

		$parameters = array(
			'prevPageUrl' => $pageUrls->prev,
			'nextPageUrl' => $pageUrls->next,
			'entity'      => $entity,
			'joins'       => $paginator,
		);

		if ($request->isXmlHttpRequest()) {
			return $this->render('@LadbCore/Core/Join/list-byentity-xhr.html.twig', $parameters);
		}
		return $parameters;
	}

}