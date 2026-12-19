<?php

namespace Ladb\CoreBundle\Controller\Core;

use Ladb\CoreBundle\Entity\Qa\Question;
use Ladb\CoreBundle\Manager\Core\CommentManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Ladb\CoreBundle\Controller\AbstractController;
use Ladb\CoreBundle\Controller\PublicationControllerTrait;
use Ladb\CoreBundle\Entity\Knowledge\Value\BaseValue;
use Ladb\CoreBundle\Entity\Core\Comment;
use Ladb\CoreBundle\Form\Type\Core\CommentType;
use Ladb\CoreBundle\Model\CommentableInterface;
use Ladb\CoreBundle\Model\WatchableChildInterface;
use Ladb\CoreBundle\Model\IndexableInterface;
use Ladb\CoreBundle\Model\HiddableInterface;
use Ladb\CoreBundle\Utils\PicturedUtils;
use Ladb\CoreBundle\Utils\SearchUtils;
use Ladb\CoreBundle\Utils\CommentableUtils;
use Ladb\CoreBundle\Utils\FieldPreprocessorUtils;
use Ladb\CoreBundle\Utils\TypableUtils;
use Ladb\CoreBundle\Utils\MentionUtils;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Doctrine\ORM\EntityManagerInterface;

#[Route(path: '/commentaires')]
class CommentController extends AbstractController {

	use PublicationControllerTrait;

	private function _retrieveRelatedEntity($entityType, $entityId, TypableUtils $typableUtils) {
		try {
			$entity = $typableUtils->findTypable($entityType, $entityId);
		} catch (\Exception $e) {
			throw $this->createNotFoundException($e->getMessage());
		}
		if (!($entity instanceof CommentableInterface)) {
			throw $this->createNotFoundException('Entity must implements CommentableInterface.');
		}
		return $entity;
	}

	/////
	#[Route(path: '/{entityType}/{entityId}/{parentId}/new', requirements: ['entityType' => '\d+', 'entityId' => '\d+', 'parentId' => '\d+'], name: 'core_comment_new')]
	#[Template('@LadbCore/Core/Comment/new-xhr.html.twig')]
	public function newAction(Request $request, $entityType, $entityId, CommentableUtils $commentUtils, FormFactoryInterface $formFactory, TypableUtils $typableUtils, $parentId = 0) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_comment_new)');
		}

		$alertTransKey = $request->query->get('alertTransKey', '');

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($entityType, $entityId, $typableUtils);
		// Neither a private content nor the answers of a draft question
		if ($entity instanceof HiddableInterface && $entity->getIsPrivate() || !$commentUtils->isCounted($entity)) {
			throw $this->createNotFoundException('Hidden entity could not be commented.');
		}

		$comment = new Comment();
		$form = $formFactory->createNamed(CommentType::DEFAULT_BLOCK_PREFIX.'_'.$entityType.'_'.$entityId.'_'.$parentId, CommentType::class, $comment);

		$mentionStrategy = $commentUtils->getMentionStrategy($entity);

		return array(
			'entityType'      => $entityType,
			'entityId'        => $entityId,
			'parentId'        => $parentId,
			'form'            => $form->createView(),
			'mentionStrategy' => $mentionStrategy,
			'alertTransKey'   => $alertTransKey
		);

	}

	#[Route(path: '/{entityType}/{entityId}/{parentId}/create', requirements: ['entityType' => '\d+', 'entityId' => '\d+', 'parentId' => '\d+'], methods: ['POST'], name: 'core_comment_create')]
	#[Template('@LadbCore/Core/Comment/new-xhr.html.twig')]
	public function createAction(Request $request, $entityType, $entityId, CommentableUtils $commentUtils, CommentableUtils $commentableUtils, FormFactoryInterface $formFactory, EntityManagerInterface $om, TypableUtils $typableUtils, $parentId = 0) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_comment_create)');
		}

		$this->createLock('core_comment_create', false, self::LOCK_TTL_CREATE_ACTION, false);

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($entityType, $entityId, $typableUtils);
		// Neither a private content nor the answers of a draft question
		if ($entity instanceof HiddableInterface && $entity->getIsPrivate() || !$commentUtils->isCounted($entity)) {
			throw $this->createNotFoundException('Hidden entity could not be commented.');
		}

		$commentRepository = $om->getRepository(Comment::CLASS_NAME);

		$comment = new Comment();
		$form = $formFactory->createNamed(CommentType::DEFAULT_BLOCK_PREFIX.'_'.$entityType.'_'.$entityId.'_'.$parentId, CommentType::class, $comment);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

			// Create comment

			$comment->setEntityType($entityType);
			$comment->setEntityId($entityId);
			$comment->setUser($this->getUser());

            // Add some LOVE

            if ($entityType == \Ladb\CoreBundle\Entity\Wonder\Creation::TYPE && $entityId == 23325) {
                $comment->setBody('😘');
            }

            // Retrieve parent

			$parentId = intval($parentId);
			if ($parentId > 0) {

				$parent = $commentRepository->findOneByIdAndEntityTypeAndEntityId($parentId, $entityType, $entityId);
				if (!is_null($parent)) {
					$parent->addChild($comment);
					$parent->incrementChildCount();
				}

			}

			$commentableUtils->finalizeNewComment($comment, $entity);

			return $this->render('@LadbCore/Core/Comment/create-xhr.html.twig', array( 'comment' => $comment ));
		}

		$mentionStrategy = $commentUtils->getMentionStrategy($entity);

		return array(
			'entityType'      => $entityType,
			'entityId'        => $entityId,
			'parentId'        => $parentId,
			'form'            => $form->createView(),
			'mentionStrategy' => $mentionStrategy
		);
	}

	#[Route(path: '/{id}/edit', requirements: ['id' => '\d+'], name: 'core_comment_edit')]
	#[Template('@LadbCore/Core/Comment/edit-xhr.html.twig')]
	public function editAction(Request $request, $id, CommentableUtils $commentUtils, FormFactoryInterface $formFactory, EntityManagerInterface $om, TypableUtils $typableUtils) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_comment_edit)');
		}

		$commentRepository = $om->getRepository(Comment::CLASS_NAME);

		$comment = $commentRepository->findOneById($id);
		if (is_null($comment)) {
			throw $this->createNotFoundException('Unable to find Comment entity (id='.$id.').');
		}
		if (!$this->isGranted('ROLE_ADMIN') && $comment->getUser()->getId() != $this->getUser()->getId()) {
			throw $this->createNotFoundException('Not allowed (core_comment_edit)');
		}

		$form = $formFactory->createNamed(CommentType::DEFAULT_BLOCK_PREFIX.'_'.$comment->getEntityType().'_'.$comment->getEntityId(), CommentType::class, $comment);

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($comment->getEntityType(), $comment->getEntityId(), $typableUtils);

		$mentionStrategy = $commentUtils->getMentionStrategy($entity);

		return array(
			'comment'         => $comment,
			'form'            => $form->createView(),
			'mentionStrategy' => $mentionStrategy
		);
	}

	#[Route(path: '/{id}/update', requirements: ['id' => '\d+'], methods: ['POST'], name: 'core_comment_update')]
	#[Template('@LadbCore/Core/Comment/edit-xhr.html.twig')]
	public function updateAction(Request $request, $id, CommentableUtils $commentUtils, FieldPreprocessorUtils $fieldPreprocessorUtils, FormFactoryInterface $formFactory, MentionUtils $mentionUtils, EntityManagerInterface $om, PicturedUtils $picturedUtils, TypableUtils $typableUtils) {
		if (!$request->isXmlHttpRequest()) {
			throw $this->createNotFoundException('Only XML request allowed (core_comment_update)');
		}

		$commentRepository = $om->getRepository(Comment::CLASS_NAME);

		$comment = $commentRepository->findOneById($id);
		if (is_null($comment)) {
			throw $this->createNotFoundException('Unable to find Comment entity (id='.$id.').');
		}
		if (!$this->isGranted('ROLE_ADMIN') && $comment->getUser()->getId() != $this->getUser()->getId()) {
			throw $this->createNotFoundException('Not allowed (core_comment_update)');
		}

		$picturedUtils->resetPictures($comment); // Reset pictures array to consider form pictures order

		$form = $formFactory->createNamed(CommentType::DEFAULT_BLOCK_PREFIX.'_'.$comment->getEntityType().'_'.$comment->getEntityId(), CommentType::class, $comment);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

            // Add some LOVE

            if ($comment->getEntityType() == \Ladb\CoreBundle\Entity\Wonder\Creation::TYPE && $comment->getEntityId() == 23325) {
                $comment->setBody('😘');
            }

			$fieldPreprocessorUtils->preprocessFields($comment);

			$om->flush();

			// Process mentions
			$mentionUtils->processMentions($comment);

			return $this->render('@LadbCore/Core/Comment/update-xhr.html.twig', array( 'comment' => $comment ));
		}

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($comment->getEntityType(), $comment->getEntityId(), $typableUtils);

		$mentionStrategy = $commentUtils->getMentionStrategy($entity);

		return array(
			'comment'         => $comment,
			'form'            => $form->createView(),
			'mentionStrategy' => $mentionStrategy
		);
	}

	#[Route(path: '/{id}/delete', requirements: ['id' => '\d+'], name: 'core_comment_delete')]
	#[Template('@LadbCore/Core/Comment/delete-xhr.html.twig')]
	public function deleteAction($id, CommentableUtils $commentableUtils, EntityManagerInterface $om, SearchUtils $searchUtils, TypableUtils $typableUtils) {
		$commentRepository = $om->getRepository(Comment::CLASS_NAME);

		$comment = $commentRepository->findOneById($id);
		if (is_null($comment)) {
			throw $this->createNotFoundException('Unable to find Comment entity (id='.$id.').');
		}
		if (!$this->isGranted('ROLE_ADMIN') && ($comment->getUser()->getId() != $this->getUser()->getId() || $comment->getChildCount() > 0)) {
			throw $this->createNotFoundException('Not allowed (core_comment_delete)');
		}

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($comment->getEntityType(), $comment->getEntityId(), $typableUtils);

		// Delete comment

		$commentableUtils->deleteComment($comment, $entity, $om, false);

		$om->flush();

		// Update index
		if (isset($entity) && $entity instanceof IndexableInterface) {
			$searchUtils->replaceEntityInIndex($entity);
		}

		return array();
	}

	#[Route(path: '/{id}', requirements: ['id' => '\d+'], name: 'core_comment_show')]
	public function showAction($id, EntityManagerInterface $om, TypableUtils $typableUtils) {
		$commentRepository = $om->getRepository(Comment::CLASS_NAME);

		$comment = $commentRepository->findOneById($id);
		if (is_null($comment)) {
			throw $this->createNotFoundException('Unable to find Comment entity (id='.$id.').');
		}

		// Retrieve related entity

		$entity = $this->_retrieveRelatedEntity($comment->getEntityType(), $comment->getEntityId(), $typableUtils);
		$this->assertTypableShowable($entity, 'core_comment_show');
		if ($entity instanceof WatchableChildInterface && !($entity instanceof BaseValue)) {
			$entity = $typableUtils->findTypable($entity->getParentEntityType(), $entity->getParentEntityId());
		}

		return $this->redirect($typableUtils->getUrlAction($entity).'#_comment_'.$comment->getId());
	}

	#[Route(path: '/{id}/admin/moveup', requirements: ['id' => '\d+'], name: 'core_comment_admin_moveup')]
	#[Template('@LadbCore/Core/Comment/moveup-xhr.html.twig')]
	#[IsGranted('ROLE_ADMIN', statusCode: 404, message: 'Not allowed (core_comment_admin_moveup)')]
	public function adminMoveupAction($id, EntityManagerInterface $om) {
		$commentRepository = $om->getRepository(Comment::CLASS_NAME);

		$comment = $commentRepository->findOneById($id);
		if (is_null($comment)) {
			throw $this->createNotFoundException('Unable to find Comment entity (id='.$id.').');
		}

		// Moveup comment

		$parent = $comment->getParent();
		if ($parent) {
			$parent->removeChild($comment);
			$parent->incrementChildCount(-1);
		}

		$om->flush();

		return array();
	}

	#[Route(path: '/{id}/{questionId}/admin/converttoanswer', requirements: ['id' => '\d+', 'questionId' => '\d+'], name: 'core_comment_admin_converttoanswer')]
	#[IsGranted('ROLE_ADMIN', statusCode: 404, message: 'Not allowed (core_comment_admin_converttoanswer)')]
	public function adminConvertToAnswerAction($id, $questionId, CommentManager $commentManager, EntityManagerInterface $om, TranslatorInterface $translator) {
		$commentRepository = $om->getRepository(Comment::CLASS_NAME);
		$questionRepository = $om->getRepository(Question::CLASS_NAME);

		$comment = $commentRepository->findOneById($id);
		if (is_null($comment)) {
			throw $this->createNotFoundException('Unable to find Comment entity (id='.$id.').');
		}
		$question = $questionRepository->findOneById($questionId);
		if (is_null($question)) {
			throw $this->createNotFoundException('Unable to find Question entity (id='.$id.').');
		}

		// Convert
		$answer = $commentManager->convertToAnswer($comment, $question);

		// Flashbag
		$this->addFlash('success', $translator->trans('comment.admin.alert.converttoanswer_success'));

		return $this->redirect($this->generateUrl('core_qa_answer_show', array( 'id' => $answer->getId() )));
	}


}