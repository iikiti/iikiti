<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Content\Publishing\Attribute\PublishableObject;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\LexemeRepository;

/**
 * Lexeme entity.
 */
#[ORM\Entity(repositoryClass: LexemeRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[ApiResource(graphQlOperations: [])]
#[PublishableObject(supportsUnpublish: true, publishOnCreate: false)]
class Lexeme extends DbObject
{
}
