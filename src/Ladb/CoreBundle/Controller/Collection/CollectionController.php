<?php

namespace Ladb\CoreBundle\Controller\Collection;

use Ladb\CoreBundle\Controller\PublicationControllerTrait;
use Ladb\CoreBundle\Entity\Collection\Entry;
use Ladb\CoreBundle\Utils\CollectionnableUtils;
use Ladb\CoreBundle\Utils\PaginatorUtils;
use Ladb\CoreBundle\Utils\TypableUtils;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Component\HttpFoundation\Request;
use Ladb\CoreBundle\Utils\FieldPreprocessorUtils;
use Ladb\CoreBundle\Utils\TagUtils;
use Ladb\CoreBundle\Utils\CommentableUtils;
use Ladb\CoreBundle\Utils\FollowerUtils;
use Ladb\CoreBundle\Utils\LikableUtils;
use Ladb\CoreBundle\Utils\SearchUtils;
use Ladb\CoreBundle\Utils\WatchableUtils;
use Ladb\CoreBundle\Entity\Collection\Collection;
use Ladb\CoreBundle\Event\PublicationEvent;
use Ladb\CoreBundle\Event\PublicationListener;
use Ladb\CoreBundle\Event\PublicationsEvent;
use Ladb\CoreBundle\Manager\Core\WitnessManager;
use Ladb\CoreBundle\Manager\Collection\CollectionManager;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Form\Type\Collection\CollectionType;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Doctrine\ORM\EntityManagerInterface;

#[Route(path: '/collections')]
class CollectionController extends AbstractCollectionBasedController {

	use PublicationControllerTrait;

	#[Route(path: '/new', name: 'core_collection_new')]
	#[Template('@LadbCore/Collection/Collection/new.html.twig')]
	public function newAction(Request $request, TagUtils $tagUtils) {

		$collection = new Collection();
		$form = $this->createForm(CollectionType::class, $collection);

		return array(
			'form'         => $form->createView(),
			'tagProposals' => $tagUtils->getProposals($collection),
			'entityType'   => $request->query->get('entityType', null),
			'entityId'     => $request->query->get('entityId', null),
		);
	}

	#[Route(path: '/create', methods: ['POST'], name: 'core_collection_create')]
	#[Template('@LadbCore/Collection/Collection/new.html.twig')]
	public function createAction(Request $request, CollectionnableUtils $collectionnableUtils, EventDispatcherInterface $dispatcher, FieldPreprocessorUtils $fieldPreprocessorUtils, EntityManagerInterface $om, TagUtils $tagUtils, TranslatorInterface $translator, TypableUtils $typableUtils) {

		$this->createLock('core_collection_create', false, self::LOCK_TTL_CREATE_ACTION, false);

		$collection = new Collection();
		$form = $this->createForm(CollectionType::class, $collection);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

			$fieldPreprocessorUtils->preprocessFields($collection);

			$collection->setUser($this->getUser());
			$this->getUser()->getMeta()->incrementPrivateCollectionCount();

			$om->persist($collection);
			$om->flush();

			// Dispatch publication event
			$dispatcher->dispatch(new PublicationEvent($collection), PublicationListener::PUBLICATION_CREATED);

			// Check auto add
			$entityType = $request->query->get('entityType', null);
			$entityId = $request->query->get('entityId', null);
			if (!is_null($entityType) && !is_null($entityId)) {

				// Retrieve related entity
				$entity = $this->_retrieveRelatedEntity($entityType, $entityId);

				// Create entry
				try {
					$collectionnableUtils->createEntry($entity, $collection);
				} catch (\Exception $e) {
					throw $this->createNotFoundException($e->getMessage());
				}

				// Flashbag
				$this->addFlash('success', $translator->trans('collection.collection.form.alert.auto_add_success', array( '%title%' => htmlspecialchars($entity->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE), '%collection%' => htmlspecialchars($collection->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE) )));

				return $this->redirect($typableUtils->getUrlAction($entity));
			}

			return $this->redirect($this->generateUrl('core_collection_show', array( 'id' => $collection->getId() )));
		}

		// Flashbag
		$this->addFlash('error', $translator->trans('default.form.alert.error'));

		return array(
			'collection'   => $collection,
			'form'         => $form->createView(),
			'tagProposals' => $tagUtils->getProposals($collection),
			'entityType'   => $request->query->get('entityType', null),
			'entityId'     => $request->query->get('entityId', null),
		);
	}

	#[Route(path: '/{id}/lock', requirements: ['id' => '\d+'], defaults: ['lock' => true], name: 'core_collection_lock')]
	#[Route(path: '/{id}/unlock', requirements: ['id' => '\d+'], defaults: ['lock' => false], name: 'core_collection_unlock')]
	public function lockUnlockAction($id, $lock, CollectionManager $collectionManager, TranslatorInterface $translator) {

		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertLockUnlockable($collection, $lock);

		if ($collection->getIsLocked() === $lock) {
			throw $this->createNotFoundException('Already '.($lock ? '' : 'un').'locked (core_collection_lock or core_collection_unlock)');
		}

		// Lock or Unlock
		if ($lock) {
			$collectionManager->lock($collection);
		} else {
			$collectionManager->unlock($collection);
		}

		// Flashbag
		$this->addFlash('success', $translator->trans('collection.collection.form.alert.'.($lock ? 'lock' : 'unlock').'_success', array( '%title%' => htmlspecialchars($collection->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE) )));

		return $this->redirect($this->generateUrl('core_collection_show', array( 'id' => $collection->getSluggedId() )));
	}

	#[Route(path: '/{id}/publish', requirements: ['id' => '\d+'], name: 'core_collection_publish')]
	public function publishAction($id, CollectionManager $collectionManager, TranslatorInterface $translator) {

		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertPublishable($collection);

		// Publish
		$collectionManager->publish($collection);

		// Flashbag
		$this->addFlash('success', $translator->trans('collection.collection.form.alert.publish_success', array( '%title%' => htmlspecialchars($collection->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE) )));

		return $this->redirect($this->generateUrl('core_collection_show', array( 'id' => $collection->getSluggedId() )));
	}

	#[Route(path: '/{id}/unpublish', requirements: ['id' => '\d+'], name: 'core_collection_unpublish')]
	public function unpublishAction(Request $request, $id, CollectionManager $collectionManager, TranslatorInterface $translator) {

		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertUnpublishable($collection);

		// Unpublish
		$collectionManager->unpublish($collection);

		// Flashbag
		$this->addFlash('success', $translator->trans('collection.collection.form.alert.unpublish_success', array( '%title%' => htmlspecialchars($collection->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE) )));

		// Return to
		$returnToUrl = $request->query->get('rtu');
		if (is_null($returnToUrl)) {
			$returnToUrl = $this->getRefererUrl($request);
		}

		return $this->redirect($returnToUrl);
	}

	#[Route(path: '/{id}/edit', requirements: ['id' => '\d+'], name: 'core_collection_edit')]
	#[Template('@LadbCore/Collection/Collection/edit.html.twig')]
	public function editAction($id, TagUtils $tagUtils) {

		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertEditabable($collection);

		$form = $this->createForm(CollectionType::class, $collection);

		return array(
			'collection'   => $collection,
			'form'         => $form->createView(),
			'tagProposals' => $tagUtils->getProposals($collection),
		);
	}

	#[Route(path: '/{id}/update', requirements: ['id' => '\d+'], methods: ['POST'], name: 'core_collection_update')]
	#[Template('@LadbCore/Collection/Collection/edit.html.twig')]
	public function updateAction(Request $request, $id, EventDispatcherInterface $dispatcher, FieldPreprocessorUtils $fieldPreprocessorUtils, EntityManagerInterface $om, TagUtils $tagUtils, TranslatorInterface $translator) {
		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertEditabable($collection);

		$previouslyUsedTags = $collection->getTags()->toArray();	// Need to be an array to copy values

		$form = $this->createForm(CollectionType::class, $collection);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

			$fieldPreprocessorUtils->preprocessFields($collection);

			if ($collection->getUser()->getId() == $this->getUser()->getId()) {
				$collection->setUpdatedAt(new \DateTime());
			}

			$om->flush();

			// Dispatch publication event
			$dispatcher->dispatch(new PublicationEvent($collection, array( 'previouslyUsedTags' => $previouslyUsedTags )), PublicationListener::PUBLICATION_UPDATED);

			// Flashbag
			$this->addFlash('success', $translator->trans('collection.collection.form.alert.update_success', array( '%title%' => htmlspecialchars($collection->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE) )));

			// Regenerate the form
			$form = $this->createForm(CollectionType::class, $collection);

		} else {

			// Flashbag
			$this->addFlash('error', $translator->trans('default.form.alert.error'));

		}

		return array(
			'collection'   => $collection,
			'form'         => $form->createView(),
			'tagProposals' => $tagUtils->getProposals($collection),
		);
	}

	#[Route(path: '/{id}/delete', requirements: ['id' => '\d+'], name: 'core_collection_delete')]
	public function deleteAction($id, CollectionManager $collectionManager, TranslatorInterface $translator) {

		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertDeletable($collection);

		// Delete
		$collectionManager->delete($collection);

		// Flashbag
		$this->addFlash('success', $translator->trans('collection.collection.form.alert.delete_success', array( '%title%' => htmlspecialchars($collection->getTitle(), ENT_QUOTES | ENT_SUBSTITUTE) )));

		return $this->redirect($this->generateUrl('core_collection_list'));
	}

	#[Route(path: '/{id}/widget', requirements: ['id' => '\d+'], name: 'core_collection_widget')]
	#[Template('@LadbCore/Collection/Collection/widget-xhr.html.twig')]
	public function widgetAction(Request $request, $id) {

		$collection = $this->retrievePublication($id, Collection::CLASS_NAME);
		$this->assertShowable($collection, true);

		return array(
			'collection' => $collection,
		);
	}

	#[Route(path: '/', name: 'core_collection_list')]
	#[Route(path: '/{page}', requirements: ['page' => '\d+'], name: 'core_collection_list_page')]
	#[Template('@LadbCore/Collection/Collection/list.html.twig')]
	public function listAction(Request $request, EventDispatcherInterface $dispatcher, SearchUtils $searchUtils, $page = 0) {

		// Elasticsearch paginiation limit
		if ($page > 624) {
			throw $this->createNotFoundException('Page limit reached (core_collection_list_page)');
		}

		$searchParameters = $searchUtils->searchPaginedEntities(
			$request,
			$page,
			function($facet, &$filters, &$sort, &$noGlobalFilters, &$couldUseDefaultSort) use ($searchUtils) {
				switch ($facet->name) {

					// Filters /////

					case 'admin-all':
						if ($this->isGranted('ROLE_ADMIN')) {

							$filters[] = new \Elastica\Query\MatchAll();

							$sort = array( 'changedAt' => array( 'order' => 'desc' ) );

							$noGlobalFilters = true;
						}
						break;

					case 'mine':

						if ($this->isGranted('ROLE_USER')) {

							$filter = new \Elastica\Query\MatchPhrase('user.username', $this->getUser()->getUsernameCanonical());
							$filters[] = $filter;

						}

						break;

					case 'period':

						if ($facet->value == 'last7days') {

							$filters[] = new \Elastica\Query\Range('createdAt', array( 'gte' => 'now-7d/d' ));

						} elseif ($facet->value == 'last30days') {

							$filters[] = new \Elastica\Query\Range('createdAt', array( 'gte' => 'now-30d/d' ));

						}

						break;

					case 'tag':

						$filter = new \Elastica\Query\QueryString($facet->value);
						$filter->setFields(array( 'tags.label^2' ));
						$filters[] = $filter;

						break;

					case 'author':

						$filter = new \Elastica\Query\QueryString($facet->value);
						$filter->setFields(array( 'user.displayname', 'user.fullname', 'user.username'  ));
						$filters[] = $filter;

						break;

					// Sorters /////

					case 'sort-recent':
						$sort = array( 'changedAt' => array( 'order' => $searchUtils->getSorterOrder($facet) ) );
						break;

					case 'sort-popular-views':
						$sort = array( 'viewCount' => array( 'order' => $searchUtils->getSorterOrder($facet) ) );
						break;

					case 'sort-popular-likes':
						$sort = array( 'likeCount' => array( 'order' => $searchUtils->getSorterOrder($facet) ) );
						break;

					case 'sort-popular-comments':
						$sort = array( 'commentCount' => array( 'order' => $searchUtils->getSorterOrder($facet) ) );
						break;

					case 'sort-random':
						$sort = array( 'randomSeed' => isset($facet->value) ? $facet->value : '' );
						break;

					/////

					default:
						if (is_null($facet->name)) {

							$filter = new \Elastica\Query\QueryString($facet->value);
							$filter->setFields(array( 'title^300', 'body', 'tags.label^2' ));
							$filters[] = $filter;

							$couldUseDefaultSort = false;

						}

				}
			},
			function(&$filters, &$sort) {

				$sort = array( 'changedAt' => array( 'order' => 'desc' ) );

			},
			function(&$filters) {

				$user = $this->getUser();
				$publicVisibilityFilter = new \Elastica\Query\Range('visibility', array( 'gte' => HiddableInterface::VISIBILITY_PUBLIC ));
				if (!is_null($user)) {

					$filter = new \Elastica\Query\BoolQuery();
					$filter->addShould(
						$publicVisibilityFilter
					);
					$filter->addShould(
						(new \Elastica\Query\BoolQuery())
							->addFilter(new \Elastica\Query\MatchPhrase('user.username', $user->getUsername()))
							->addFilter(new \Elastica\Query\Range('visibility', array( 'gte' => HiddableInterface::VISIBILITY_PRIVATE )))
					);

				} else {
					$filter = $publicVisibilityFilter;
				}
				$filters[] = $filter;

			},
			'fos_elastica.index.collection_collection',
			\Ladb\CoreBundle\Entity\Collection\Collection::CLASS_NAME,
			'core_collection_list_page'
		);

		// Dispatch publication event
		$dispatcher->dispatch(new PublicationsEvent($searchParameters['entities'], !$request->isXmlHttpRequest()), PublicationListener::PUBLICATIONS_LISTED);

		$parameters = array_merge($searchParameters, array(
			'collections' => $searchParameters['entities'],
		));

		if ($request->isXmlHttpRequest()) {
			return $this->render('@LadbCore/Collection/Collection/list-xhr.html.twig', $parameters);
		}

		return $parameters;
	}

	#[Route(path: '/available/{entityType}/{entityId}', requirements: ['entityType' => '\d+', 'entityId' => '\d+'], name: 'core_collection_list_available')]
	#[Route(path: '/available/{entityType}/{entityId}/{page}', requirements: ['entityType' => '\d+', 'entityId' => '\d+', 'page' => '\d+'], name: 'core_collection_list_available_page')]
	#[Template('@LadbCore/Collection/Collection/list-available-xhr.html.twig')]
	public function listAvailableAction($entityType, $entityId, CollectionnableUtils $collectionnableUtils, EntityManagerInterface $om, PaginatorUtils $paginatorUtils, $page = 0) {
		$collectionRepository = $om->getRepository(Collection::CLASS_NAME);

		// Retrieve related entity
		$entity = $this->_retrieveRelatedEntity($entityType, $entityId);
		$this->assertTypableShowable($entity, 'core_collection_list_available');

		$offset = $paginatorUtils->computePaginatorOffset($page);
		$limit = $paginatorUtils->computePaginatorLimit($page);
		$paginator = $collectionRepository->findPaginedByUser($this->getUser(), $offset, $limit);
		$pageUrls = $paginatorUtils->generatePrevAndNextPageUrl('core_collection_list_available_page', array( 'entityType' => $entityType, 'entityId' => $entityId ), $page, $paginator->count());

		// Compute entryContexts
		$entryContexts = array();
		foreach ($paginator as $collection) {
			$entryContexts[] = $collectionnableUtils->getEntryContext($collection, $entity);
		}

		$parameters = array(
			'prevPageUrl'   => $pageUrls->prev,
			'nextPageUrl'   => $pageUrls->next,
			'collections'   => $paginator,
			'entity'        => $entity,
			'entryContexts' => $entryContexts,
		);

		if ($page > 0) {
			return $this->render('@LadbCore/Collection/Collection/list-available-n-xhr.html.twig', $parameters);
		}

		return $parameters;
	}

	#[Route(path: '/{entityType}/{entityId}', requirements: ['entityType' => '\d+', 'entityId' => '\d+'], name: 'core_collection_list_byentity')]
	#[Route(path: '/{entityType}/{entityId}/{page}', requirements: ['entityType' => '\d+', 'entityId' => '\d+', 'page' => '\d+'], name: 'core_collection_list_byentity_page')]
	#[Template('@LadbCore/Collection/Collection/list-byentity.html.twig')]
	public function listByEntityAction(Request $request, $entityType, $entityId, EntityManagerInterface $om, PaginatorUtils $paginatorUtils, $page = 0) {
		$collectionRepository = $om->getRepository(Collection::CLASS_NAME);

		// Retrieve related entity
		$entity = $this->_retrieveRelatedEntity($entityType, $entityId);
		$this->assertTypableShowable($entity, 'core_collection_list_byentity');

		$offset = $paginatorUtils->computePaginatorOffset($page, 9, 5);
		$limit = $paginatorUtils->computePaginatorLimit($page, 9, 5);
		$paginator = $collectionRepository->findPaginedByEntity($entity, $offset, $limit);
		$pageUrls = $paginatorUtils->generatePrevAndNextPageUrl('core_collection_list_byentity_page', array( 'entityType' => $entityType, 'entityId' => $entityId ), $page, $paginator->count());

		$parameters = array(
			'prevPageUrl'   => $pageUrls->prev,
			'nextPageUrl'   => $pageUrls->next,
			'collections'   => $paginator,
			'entity'        => $entity,
		);

		if ($request->isXmlHttpRequest()) {
			return $this->render('@LadbCore/Collection/Collection/list-byentity-n-xhr.html.twig', $parameters);
		}

		return $parameters;
	}

	#[Route(path: '/{id}.html', name: 'core_collection_show')]
	#[Route(path: '/{id}/tab/{entityType}', requirements: ['id' => '\d+', 'entityType' => '\d+'], name: 'core_collection_show_type')]
	#[Route(path: '/{id}/tab/{entityType}/{page}', requirements: ['id' => '\d+', 'entityType' => '\d+', 'page' => '\d+'], name: 'core_collection_show_type_page')]
	#[Template('@LadbCore/Collection/Collection/showAbout.html.twig')]
	public function showAction(Request $request, $id, CollectionnableUtils $collectionnableUtils, CommentableUtils $commentableUtils, EventDispatcherInterface $dispatcher, FollowerUtils $followerUtils, LikableUtils $likableUtils, EntityManagerInterface $om, PaginatorUtils $paginatorUtils, TypableUtils $typableUtils, WatchableUtils $watchableUtils, WitnessManager $witnessManager, $entityType = 0, $page = 0) {

		// Retrieve collection
		$collection = $this->_retrieveCollection($id);

		if (!$collection->getIsPublic()) {
			if (!$this->isGranted('ROLE_ADMIN') && (is_null($this->getUser()) || $collection->getUser() != $this->getUser())) {
				if ($response = $witnessManager->checkResponse(Collection::TYPE, $id)) {
					return $response;
				}
				throw $this->createNotFoundException('Not allowed (core_collection_show)');
			}
		}

		// Dispatch publication event
		$dispatcher->dispatch(new PublicationEvent($collection), PublicationListener::PUBLICATION_SHOWN);

		$parameters = array(
			'entityType'        => $entityType,
			'collection'        => $collection,
			'permissionContext' => $this->getPermissionContext($collection),
			'likeContext'       => $likableUtils->getLikeContext($collection, $this->getUser()),
			'watchContext'      => $watchableUtils->getWatchContext($collection, $this->getUser()),
			'commentContext'    => $commentableUtils->getCommentContext($collection),
			'collectionContext' => $collectionnableUtils->getCollectionContext($collection),
			'followerContext'   => $followerUtils->getFollowerContext($collection->getUser(), $this->getUser()),
		);

		if ($entityType > 0) {

			$entryRepository = $om->getRepository(Entry::CLASS_NAME);

			$offset = $paginatorUtils->computePaginatorOffset($page);
			$limit = $paginatorUtils->computePaginatorLimit($page);
			$paginator = $entryRepository->findPaginedByEntityTypeAndCollection($entityType, $collection, $offset, $limit);
			$pageUrls = $paginatorUtils->generatePrevAndNextPageUrl('core_collection_show_type_page', array( 'id' => $collection->getId(), 'entityType' => $entityType ), $page, $paginator->count());

			$entityIds = array();
			foreach ($paginator as $entry) {
				$entityIds[] = $entry->getEntityId();
			}
			$entities = $typableUtils->findTypables($entityType, $entityIds);

			$parameters = array_merge($parameters, array(
				'prevPageUrl' => $pageUrls->prev,
				'nextPageUrl' => $pageUrls->next,
				'entries'     => $paginator,
				'entities'    => $entities,
			));

			if ($request->isXmlHttpRequest()) {
				return $this->render('@LadbCore/Collection/Collection/showEntities-xhr.html.twig', $parameters);
			}
			return $this->render('@LadbCore/Collection/Collection/showEntities.html.twig', $parameters);

		}

		return $parameters;
	}

}
