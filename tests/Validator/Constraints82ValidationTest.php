<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Validator;

use iikiti\CMS\ApiResource\PluginConfigurationOperation;
use iikiti\CMS\ApiResource\SiteGroupResource;
use iikiti\CMS\Entity\Batch\BatchSchedule;
use iikiti\CMS\Entity\Object\Site;
use Symfony\Bridge\Doctrine\Validator\Constraints\EntityExists;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class Constraints82ValidationTest extends KernelTestCase
{
	public function testBatchScheduleCronConstraintRejectsInvalidExpressionAndAcceptsValid(): void
	{
		$validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

		$schedule = new BatchSchedule('nightly', 'content_cleanup', '*/15 * * * *', 'UTC', 'global', null, [], true, false, null);
		self::assertCount(0, $validator->validateProperty($schedule, 'cronExpression'));

		$violations = $validator->validatePropertyValue(BatchSchedule::class, 'cronExpression', 'not a cron');
		self::assertGreaterThan(0, count($violations));
	}

	public function testAudioConstraintValidatesMimeAndSizeWithoutFfprobeMetadataOptions(): void
	{
		$validator = Validation::createValidator();
		$tmp = tempnam(sys_get_temp_dir(), 'iikiti_audio_test_');
		self::assertIsString($tmp);
		// Minimal valid RIFF/WAVE header so finfo detects audio/x-wav.
		file_put_contents($tmp, "RIFF$\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00D\xac\x00\x00\x88X\x01\x00\x02\x00\x10\x00data\x00\x00\x00\x00");
		try {
			$audioFile = new UploadedFile($tmp, 'clip.wav', 'audio/wav', UPLOAD_ERR_OK, true);
			self::assertCount(0, $validator->validate($audioFile, new Assert\Audio(maxSize: 1024)));

			file_put_contents($tmp, 'plain text payload');
			$textFile = new UploadedFile($tmp, 'notes.txt', 'text/plain', UPLOAD_ERR_OK, true);
			self::assertGreaterThan(0, count($validator->validate($textFile, new Assert\Audio(maxSize: 1024))));
		} finally {
			@unlink($tmp);
		}
	}

	public function testEntityExistsConstraintsRejectMissingSitesInKernelValidator(): void
	{
		self::bootKernel();

		$reflConfig = new \ReflectionProperty(PluginConfigurationOperation::class, 'siteId');
		$seqAttrs = $reflConfig->getAttributes(Assert\Sequentially::class);
		self::assertCount(1, $seqAttrs);
		$seq = $seqAttrs[0]->newInstance();
		self::assertIsArray($seq->constraints);
		self::assertInstanceOf(Assert\Regex::class, $seq->constraints[0] ?? null);
		self::assertInstanceOf(Assert\LessThanOrEqual::class, $seq->constraints[1] ?? null);
		self::assertInstanceOf(EntityExists::class, $seq->constraints[2] ?? null);
		self::assertSame(Site::class, $seq->constraints[2]->entityClass);

		/** @var ValidatorInterface $validator */
		$validator = self::getContainer()->get(ValidatorInterface::class);

		$missingOp = new PluginConfigurationOperation(slug: 'sample', siteId: '999999999');
		self::assertGreaterThan(0, count($validator->validate($missingOp)));

		$missingGroup = new SiteGroupResource(name: 'grp', label: 'Group', siteIds: ['999999999']);
		self::assertGreaterThan(0, count($validator->validate($missingGroup)));
	}
}
