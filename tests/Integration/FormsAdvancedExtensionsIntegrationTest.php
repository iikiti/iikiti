<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\Forms\Document\FormDocumentService;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormDraft;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Service\FormDraftService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FormsAdvancedExtensionsIntegrationTest extends KernelTestCase
{
	public function testSaveResumeAndCompleteDraftLifecycle(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		$site = $em->getRepository(Site::class)->findOneBy([]);
		if (!$site instanceof Site || null === $site->getId()) {
			self::markTestSkipped('No Site row available in test database.');
		}
		$siteId = (int) $site->getId();
		SiteRegistry::pushSite($site);
		$slug = 'draft-test-'.bin2hex(random_bytes(4));
		$form = null;

		try {
			$form = new FormDefinition($siteId, $slug, 'Draft Test Form');
			$form->setFieldsSchema([
				['name' => 'full_name', 'label' => 'Full Name', 'type' => 'text', 'required' => true],
				['name' => 'secret_pw', 'label' => 'Password', 'type' => 'password'],
			]);
			$form->setSaveResumeConfig(['enabled' => true, 'ttlDays' => 7]);
			$em->persist($form);
			$em->flush();

			/** @var FormDraftService $draftService */
			$draftService = $container->get(FormDraftService::class);
			try {
				$saved = $draftService->saveDraft($form, [
					'full_name' => 'Alan Turing',
					'secret_pw' => 'never-store-me',
				]);
			} catch (\UnexpectedValueException) {
				self::markTestSkipped('ApplicationKeyring master key is not configured in this test environment.');
			}

			self::assertNotEmpty($saved->rawToken);
			self::assertSame(['full_name' => 'Alan Turing'], $saved->draft->getPayload());
			self::assertNotSame($saved->rawToken, $saved->draft->getTokenHash());

			$resumed = $draftService->resumeDraft($form, $saved->rawToken);
			self::assertInstanceOf(FormDraft::class, $resumed);
			self::assertSame(1, $resumed->getResumedCount());

			$submission = new FormSubmission($siteId, (int) $form->getId(), $form->getSlug(), ['full_name' => 'Alan Turing']);
			$em->persist($submission);
			$em->flush();

			$draftService->completeDraft($siteId, (int) $form->getId(), $saved->rawToken, $submission);
			self::assertNull($draftService->resumeDraft($form, $saved->rawToken));
		} finally {
			if ($form instanceof FormDefinition && null !== $form->getId()) {
				$em->remove($form);
				$em->flush();
			}
			SiteRegistry::popSite();
		}
	}

	public function testDirectPaymentTransactionSupportsNullableOrderIdAndSourceFields(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		$site = $em->getRepository(Site::class)->findOneBy([]);
		if (!$site instanceof Site || null === $site->getId()) {
			self::markTestSkipped('No Site row available in test database.');
		}
		$siteId = (int) $site->getId();
		$txId = null;

		try {
			$tx = PaymentTransaction::forSource(
				siteId: $siteId,
				sourceType: PaymentTransaction::SOURCE_FORM_SUBMISSION,
				sourceReference: 'form:99:pending:abc',
				gatewayCode: 'sandbox',
				idempotencyKey: 'forms-adv-'.bin2hex(random_bytes(8)),
				amount: new Money(1500, 'USD'),
			);
			$em->persist($tx);
			$em->flush();
			$txId = (int) $tx->getId();
			$em->clear();

			$reloaded = $em->find(PaymentTransaction::class, $txId);
			self::assertInstanceOf(PaymentTransaction::class, $reloaded);
			self::assertNull($reloaded->getOrderId());
			self::assertSame(PaymentTransaction::SOURCE_FORM_SUBMISSION, $reloaded->getSourceType());
			self::assertSame('form:99:pending:abc', $reloaded->getSourceReference());
			self::assertSame(1500, $reloaded->getAmount()->amountMinor);
		} finally {
			if (null !== $txId) {
				$toDelete = $em->find(PaymentTransaction::class, $txId);
				if ($toDelete instanceof PaymentTransaction) {
					$em->remove($toDelete);
					$em->flush();
				}
			}
		}
	}

	public function testGeneratesReadsAndDeletesSubmissionPdf(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		$site = $em->getRepository(Site::class)->findOneBy([]);
		if (!$site instanceof Site || null === $site->getId()) {
			self::markTestSkipped('No Site row available in test database.');
		}
		$siteId = (int) $site->getId();
		SiteRegistry::pushSite($site);
		$slug = 'pdf-test-'.bin2hex(random_bytes(4));
		$form = null;

		try {
			$form = new FormDefinition($siteId, $slug, 'PDF Test Form');
			$form->setFieldsSchema([
				['name' => 'applicant', 'label' => 'Applicant', 'type' => 'text'],
				['name' => 'sig', 'label' => 'Signature', 'type' => 'signature'],
			]);
			$em->persist($form);
			$em->flush();

			$submission = new FormSubmission($siteId, (int) $form->getId(), $slug, [
				'applicant' => 'Katherine Johnson',
				'sig' => ['mode' => 'typed', 'text' => 'Katherine Johnson', 'font' => 'script'],
			]);
			$em->persist($submission);
			$em->flush();

			/** @var FormDocumentService $docService */
			$docService = $container->get(FormDocumentService::class);
			$result = $docService->generateForSubmission($form, $submission, 'contract', issueDownloadToken: false);

			self::assertStringStartsWith('%PDF-', $result->bytes);
			self::assertStringStartsWith('%PDF-', $docService->readDocumentBytes($result->document));
			self::assertMatchesRegularExpression('~^[a-f0-9]{2}/[a-f0-9]{64}\.pdf$~', $result->document->getStorageKey());

			$docService->deleteDocument($result->document);
		} finally {
			if ($form instanceof FormDefinition && null !== $form->getId()) {
				$em->remove($form);
				$em->flush();
			}
			SiteRegistry::popSite();
		}
	}
}
