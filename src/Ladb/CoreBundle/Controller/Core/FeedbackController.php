<?php

namespace Ladb\CoreBundle\Controller\Core;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Bridge\Twig\Attribute\Template;
use Ladb\CoreBundle\Controller\AbstractController;
use Ladb\CoreBundle\Controller\PublicationControllerTrait;
use Ladb\CoreBundle\Utils\BlockBodiedUtils;
use Ladb\CoreBundle\Utils\MentionUtils;
use Ladb\CoreBundle\Utils\SearchUtils;
use Ladb\CoreBundle\Utils\FieldPreprocessorUtils;
use Ladb\CoreBundle\Utils\ActivityUtils;
use Ladb\CoreBundle\Utils\TypableUtils;
use Ladb\CoreBundle\Model\FeedbackableInterface;
use Ladb\CoreBundle\Form\Type\Core\FeedbackType;
use Ladb\CoreBundle\Event\PublicationEvent;
use Ladb\CoreBundle\Event\PublicationListener;
use Ladb\CoreBundle\Entity\Core\Feedback;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Utils\FeedbackableUtils;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Doctrine\ORM\EntityManagerInterface;

#[Route(path: '/feedbacks')]
class FeedbackController extends AbstractController {

	use PublicationControllerTrait;

	private function _retrieveRelatedEntity($entityType, $entityId, TypableUtils $typableUtils) {
		try {
			$entity = $typableUtils->findTypable($entityType, $entityId);
		} catch (\Exception $e) {
			throw $this->createNotFoundException($e->getMessage());
		}
		if (!($entity instanceof FeedbackableInterface)) {
			throw $this->createNotFoundException('Entity must implements FeedbackableInterface.');
		}
		return $entity;
	}

	/////
	#[Route(path: '/{entityType}/{entityId}/new', requirements: ['entityType' => '\d+', 'entityId' => '\d+'], name: 'core_feedback_new')]
	#[Template('@LadbCore/Core/Feedback/new-xhr.html.twig')]
	public function newAction(Request $request, $entityType, $entityId, TypableUtils $typableUtils) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_feedback_new)');
		}

		$entity = $this->_retrieveRelatedEntity($entityType, $entityId, $typableUtils);
		if ($entity instanceof HiddableInterface && $entity->getIsPrivate()) {
			throw $this->createNotFoundException('Hidden entity could not be feedbacked.');
		}

		$feedback = new Feedback();
		$feedback->addBodyBlock(new \Ladb\CoreBundle\Entity\Core\Block\Text());	// Add a default Text body block
		$form = $this->createForm(FeedbackType::class, $feedback);

		return array(
			'entity' => $entity,
			'form'   => $form->createView(),
		);
	}

	#[Route(path: '/{entityType}/{entityId}/create', requirements: ['entityType' => '\d+', 'entityId' => '\d+'], methods: ['POST'], name: 'core_feedback_create')]
	#[Template('@LadbCore/Core/Feedback/new-xhr.html.twig')]
	public function createAction(Request $request, $entityType, $entityId, ActivityUtils $activityUtils, BlockBodiedUtils $blockUtils, EventDispatcherInterface $dispatcher, FeedbackableUtils $feedbackableUtils, FieldPreprocessorUtils $fieldPreprocessorUtils, MentionUtils $mentionUtils, EntityManagerInterface $om, TypableUtils $typableUtils) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_feedback_create)');
		}

		$this->createLock('core_feedback_create', false, self::LOCK_TTL_CREATE_ACTION, false);

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($entityType, $entityId, $typableUtils);
		if ($entity instanceof HiddableInterface && $entity->getIsPrivate()) {
			throw $this->createNotFoundException('Hidden entity could not be feedbacked.');
		}

		if (!$feedbackableUtils->getIsFeedbackable($entity, $this->getUser())) {
			throw $this->createNotFoundException('Feedback are not allowed on this entity by this user.');
		}

		$feedback = new Feedback();
		$feedback->setEntityType($entityType);
		$feedback->setEntityId($entityId);
		$feedback->setUser($this->getUser());
		$form = $this->createForm(FeedbackType::class, $feedback);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

			$blockUtils->preprocessBlocks($feedback);

			$fieldPreprocessorUtils->preprocessFields($feedback);

			$entity->setChangedAt(new \DateTime());
			$entity->setUpdatedAt(new \DateTime());

			$entity->incrementFeedbackCount();
			$this->getUser()->getMeta()->incrementFeedbackCount();

			$om->persist($feedback);
			$om->flush();

			// Process mentions
			$mentionUtils->processMentions($feedback);

			// Create activity
			$activityUtils->createFeedbackActivity($feedback, false);

			// Dispatch publication event (on entity)
			$dispatcher->dispatch(new PublicationEvent($entity), PublicationListener::PUBLICATION_CHANGED);

			$om->flush();

			return $this->render('@LadbCore/Core/Feedback/create-xhr.html.twig', array(
				'entity'          => $entity,
				'feedback'        => $feedback,
				'feedbackContext' => $feedbackableUtils->getFeedbackContext($entity, false),
			));
		}

		return array(
			'entity' => $entity,
			'form'   => $form->createView(),
		);
	}

	#[Route(path: '/{id}/edit', requirements: ['id' => '\d+'], name: 'core_feedback_edit')]
	#[Template('@LadbCore/Core/Feedback/edit-xhr.html.twig')]
	public function editAction(Request $request, $id, EntityManagerInterface $om) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_feedback_edit)');
		}

		$feedbackRepository = $om->getRepository(Feedback::CLASS_NAME);

		$feedback = $feedbackRepository->findOneById($id);
		if (is_null($feedback)) {
			throw $this->createNotFoundException('Unable to find Feedback entity (id='.$id.').');
		}
		if (!$this->isGranted('ROLE_ADMIN') && $feedback->getUser()->getId() != $this->getUser()->getId()) {
			throw $this->createNotFoundException('Not allowed (core_core_feedback_edit)');
		}

		$form = $this->createForm(FeedbackType::class, $feedback);

		return array(
			'feedback' => $feedback,
			'form'     => $form->createView(),
		);
	}

	#[Route(path: '/{id}/update', requirements: ['id' => '\d+'], methods: ['POST'], name: 'core_feedback_update')]
	#[Template('@LadbCore/Core/Feedback/edit-xhr.html.twig')]
	public function updateAction(Request $request, $id, BlockBodiedUtils $blockUtils, FeedbackableUtils $feedbackableUtils, FieldPreprocessorUtils $fieldPreprocessorUtils, MentionUtils $mentionUtils, EntityManagerInterface $om, SearchUtils $searchUtils, TypableUtils $typableUtils) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_feedback_update)');
		}

		$feedbackRepository = $om->getRepository(Feedback::CLASS_NAME);

		$feedback = $feedbackRepository->findOneById($id);
		if (is_null($feedback)) {
			throw $this->createNotFoundException('Unable to find Feedback entity (id='.$id.').');
		}
		if (!$this->isGranted('ROLE_ADMIN') && $feedback->getUser()->getId() != $this->getUser()->getId()) {
			throw $this->createNotFoundException('Not allowed (core_knowledge_book_feedback_update)');
		}

		$originalBodyBlocks = $feedback->getBodyBlocks()->toArray();	// Need to be an array to copy values

		$feedback->resetBodyBlocks(); // Reset bodyBlocks array to consider form bodyBlocks order

		$form = $this->createForm(FeedbackType::class, $feedback);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

			// Retrieve related entity
			$entity = $this->_retrieveRelatedEntity($feedback->getEntityType(), $feedback->getEntityId(), $typableUtils);

			$blockUtils->preprocessBlocks($feedback, $originalBodyBlocks);

			$fieldPreprocessorUtils->preprocessFields($feedback);

			if ($feedback->getUser()->getId() == $this->getUser()->getId()) {
				$feedback->setUpdatedAt(new \DateTime());
			}

			$om->flush();

			// Process mentions
			$mentionUtils->processMentions($feedback);

			// Search index update
			$searchUtils->replaceEntityInIndex($entity);

			return $this->render('@LadbCore/Core/Feedback/update-xhr.html.twig', array(
				'entity'          => $entity,
				'feedback'        => $feedback,
				'feedbackContext' => $feedbackableUtils->getFeedbackContext($entity, false),
			));
		}

		return array(
			'feedback' => $feedback,
			'form'     => $form->createView(),
		);
	}

	#[Route(path: '/{id}/delete', requirements: ['id' => '\d+'], name: 'core_feedback_delete')]
	public function deleteAction($id, ActivityUtils $activityUtils, FeedbackableUtils $feedbackableUtils, EntityManagerInterface $om, SearchUtils $searchUtils, TranslatorInterface $translator, TypableUtils $typableUtils) {
		$feedbackRepository = $om->getRepository(Feedback::CLASS_NAME);

		$feedback = $feedbackRepository->findOneById($id);
		if (is_null($feedback)) {
			throw $this->createNotFoundException('Unable to find Feedback entity (id='.$id.').');
		}
		if (!$this->isGranted('ROLE_ADMIN') && $feedback->getUser()->getId() != $this->getUser()->getId()) {
			throw $this->createNotFoundException('Not allowed (core_knowledge_book_feedback_delete)');
		}

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($feedback->getEntityType(), $feedback->getEntityId(), $typableUtils);

		// Delete comment

		$feedbackableUtils->deleteFeedback($feedback, $entity, $activityUtils, $om, false);

		$om->flush();

		// Search index update
		$searchUtils->replaceEntityInIndex($entity);

		// Flashbag
		$this->addFlash('success', $translator->trans('feedback.default.alert.delete_success'));

		return $this->redirect($typableUtils->getUrlAction($entity));
	}

	#[Route(path: '/{id}', requirements: ['id' => '\d+'], name: 'core_feedback_show')]
	public function showAction(Request $request, $id, EntityManagerInterface $om, TypableUtils $typableUtils) {
		$feedbackRepository = $om->getRepository(Feedback::CLASS_NAME);

		$feedback = $feedbackRepository->findOneById($id);
		if (is_null($feedback)) {
			throw $this->createNotFoundException('Unable to find Feedback entity (id='.$id.').');
		}

		$entity = $this->_retrieveRelatedEntity($feedback->getEntityType(), $feedback->getEntityId(), $typableUtils);
		$this->assertTypableShowable($entity, 'core_feedback_show');

		return $this->redirect($typableUtils->getUrlAction($entity).'#_feedback_'.$feedback->getId());
	}

}
