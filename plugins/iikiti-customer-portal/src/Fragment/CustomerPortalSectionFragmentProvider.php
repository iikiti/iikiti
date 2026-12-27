<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal\Fragment;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Authentication\MfaUserConfiguration;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\CMS\Web\Fragment\FragmentProviderInterface;
use iikiti\CMS\Web\Fragment\FragmentResult;
use iikiti\Extension\CustomerPortal\Service\PortalCapabilityResolver;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bCompanyMember;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Entity\B2bPurchaseApproval;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfq;
use iikiti\Extension\EcommerceCheckout\Service\CustomerAddressService;
use iikiti\Extension\EcommerceCheckout\Service\CustomerOrderQueryService;
use iikiti\Extension\EcommerceCheckout\Service\CustomerReturnService;
use iikiti\Extension\EcommerceCheckout\Service\DigitalDownloadService;
use iikiti\Extension\EcommerceCore\Contract\CustomerLicensePortalProviderInterface;
use iikiti\Extension\EcommerceCore\Contract\CustomerLoyaltyPortalProviderInterface;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionManagementService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Twig\Environment;

/**
 * Server-rendered fragment provider for all composable Customer Portal sections.
 *
 * Always marks the response uncacheable and enforces full (post-MFA) authentication
 * so personalized account data is never leaked across users or during pending MFA.
 */
final readonly class CustomerPortalSectionFragmentProvider implements FragmentProviderInterface
{
	/**
	 * @param (\Closure(): ?CustomerOrderQueryService)|null              $orderQuery
	 * @param (\Closure(): ?DigitalDownloadService)|null                 $downloadService
	 * @param (\Closure(): ?CustomerReturnService)|null                  $returnService
	 * @param (\Closure(): ?CustomerAddressService)|null                 $addressService
	 * @param (\Closure(): ?SubscriptionManagementService)|null          $subscriptionService
	 * @param (\Closure(): ?CustomerLicensePortalProviderInterface)|null $licenseProvider
	 * @param (\Closure(): ?CustomerLoyaltyPortalProviderInterface)|null $loyaltyProvider
	 */
	public function __construct(
		private Environment $twig,
		private Security $security,
		private PortalCapabilityResolver $capabilities,
		private ?MfaAuthenticationGate $mfaGate = null,
		private ?RequestCacheTagCollector $requestCacheTags = null,
		#[AutowireServiceClosure(CustomerOrderQueryService::class)]
		private ?\Closure $orderQuery = null,
		#[AutowireServiceClosure(DigitalDownloadService::class)]
		private ?\Closure $downloadService = null,
		#[AutowireServiceClosure(CustomerReturnService::class)]
		private ?\Closure $returnService = null,
		#[AutowireServiceClosure(CustomerAddressService::class)]
		private ?\Closure $addressService = null,
		#[AutowireServiceClosure(SubscriptionManagementService::class)]
		private ?\Closure $subscriptionService = null,
		private ?ProfilerTimer $profilerTimer = null,
		#[AutowireServiceClosure(CustomerLicensePortalProviderInterface::class)]
		private ?\Closure $licenseProvider = null,
		private ?EntityManagerInterface $entityManager = null,
		#[AutowireServiceClosure(CustomerLoyaltyPortalProviderInterface::class)]
		private ?\Closure $loyaltyProvider = null,
	) {
	}

	#[\Override]
	public function getName(): string
	{
		return 'iikiti-customer-portal.section';
	}

	#[\Override]
	public function render(FragmentContext $context): FragmentResult
	{
		$this->requestCacheTags?->markUncacheable('customer_portal');

		$run = function () use ($context): FragmentResult {
			$params = $context->params;
			$section = is_string($params['section'] ?? null) ? $params['section'] : 'profile';
			$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
			$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
			$caps = $this->capabilities->resolve($site);

			$user = $this->security->getUser();
			$fullyAuthed = null === $this->mfaGate || $this->mfaGate->allowsFullyAuthenticatedUser();
			if (!$user instanceof User || null === $user->getId() || !$fullyAuthed) {
				$html = $this->twig->render('@CustomerPortal/fragments/sign_in_prompt.twig', [
					'heading' => is_string($params['heading'] ?? null) ? $params['heading'] : 'Sign in required',
					'login_url' => self::sanitizeRelativeUrl(is_string($params['loginUrl'] ?? null) ? $params['loginUrl'] : '/login'),
				]);

				return new FragmentResult($html);
			}

			$userId = $user->getId();
			$data = $this->loadSectionData($section, $siteId, $userId, $user, $caps, $params);

			$html = $this->twig->render('@CustomerPortal/fragments/portal_section.twig', [
				'section' => $section,
				'params' => $params,
				'capabilities' => $caps,
				'user' => $user,
				'data' => $data,
			]);

			return new FragmentResult($html);
		};

		if (null !== $this->profilerTimer) {
			/** @var FragmentResult $result */
			$result = $this->profilerTimer->measure('iikiti.portal.fragment', $run, 'portal');

			return $result;
		}

		return $run();
	}

	/**
	 * @param array<string,bool>  $caps
	 * @param array<string,mixed> $params
	 *
	 * @return array<string,mixed>
	 */
	private function loadSectionData(string $section, int $siteId, int $userId, User $user, array $caps, array $params): array
	{
		return match ($section) {
			'orders' => $caps['ecommerceCheckout'] && $siteId > 0 ? [
				'orders' => ($this->orderQuery ? ($this->orderQuery)()?->listOrders($siteId, $userId, 1, max(1, (int) ($params['pageSize'] ?? 10)))['items'] : null) ?? [],
				'downloads' => ($params['showDownloads'] ?? true) ? (($this->downloadService ? ($this->downloadService)()?->listEntitlements($siteId, $userId) : null) ?? []) : [],
			] : ['unavailable' => true],
			'returns' => $caps['ecommerceCheckout'] && $siteId > 0 ? [
				'returns' => ($this->returnService ? ($this->returnService)()?->listReturns($siteId, $userId) : null) ?? [],
			] : ['unavailable' => true],
			'subscriptions' => $caps['ecommerceSubscriptions'] && $siteId > 0 ? [
				'subscriptions' => ($this->subscriptionService ? ($this->subscriptionService)()?->listForUser($siteId, $userId) : null) ?? [],
				'availablePlans' => ($params['allowPlanChange'] ?? true) ? (($this->subscriptionService ? ($this->subscriptionService)()?->listAvailablePlans($siteId) : null) ?? []) : [],
			] : ['unavailable' => true],
			'licenses' => $caps['ecommerceLicensing'] && $siteId > 0 ? [
				'licenses' => ($this->licenseProvider ? ($this->licenseProvider)()?->listCustomerLicenses($siteId, $userId) : null) ?? [],
			] : ['unavailable' => true],
			'loyalty' => ($caps['ecommerceLoyalty'] ?? false) && $siteId > 0 ?
				(($this->loyaltyProvider ? ($this->loyaltyProvider)()?->getCustomerLoyaltySummary($siteId, $userId, max(1, (int) ($params['ledgerLimit'] ?? 20))) : null) ?? ['unavailable' => true]) :
				['unavailable' => true],
			'addresses' => $caps['ecommerceCheckout'] && $siteId > 0 ? [
				'addresses' => ($this->addressService ? ($this->addressService)()?->list($siteId, $userId) : null) ?? [],
			] : ['unavailable' => true],
			'profile' => [
				'username' => $user->getUsername() ?? '',
				'email' => $user->getEmails()[0] ?? '',
				'locale' => $user->getPreferredLocale()?->getTag() ?? '',
				'timeZone' => $user->getTimeZone()?->getId() ?? '',
			],
			'b2b_company' => $this->loadB2bSectionData('b2b_company', $siteId, $userId, $caps),
			'b2b_approvals' => $this->loadB2bSectionData('b2b_approvals', $siteId, $userId, $caps),
			'b2b_rfqs' => $this->loadB2bSectionData('b2b_rfqs', $siteId, $userId, $caps),
			'b2b_invoices' => $this->loadB2bSectionData('b2b_invoices', $siteId, $userId, $caps),
			'b2b_quick_order' => ($caps['ecommerceB2b'] ?? false) && $siteId > 0 ? ['enabled' => true] : ['unavailable' => true],
			'security' => (static function (User $u): array {
				$cfg = new MfaUserConfiguration($u->getMultifactorPreferences() ?? []);

				return [
					'mfaEnabled' => $cfg->isEnabled(),
					'mfaMethods' => $cfg->getEnabledMethods(),
				];
			})($user),
			default => [],
		};
	}

	/**
	 * @param array<string,bool> $caps
	 *
	 * @return array<string,mixed>
	 */
	private function loadB2bSectionData(string $section, int $siteId, int $userId, array $caps): array
	{
		if (!($caps['ecommerceB2b'] ?? false) || $siteId <= 0 || null === $this->entityManager) {
			return ['unavailable' => true];
		}
		/** @var B2bCompanyMember|null $member */
		$member = $this->entityManager->getRepository(B2bCompanyMember::class)->findOneBy([
			'siteId' => $siteId,
			'userId' => $userId,
			'status' => B2bCompanyMember::STATUS_ACTIVE,
		]);
		if (!$member instanceof B2bCompanyMember) {
			return ['noCompany' => true];
		}
		/** @var B2bCompany|null $company */
		$company = $this->entityManager->getRepository(B2bCompany::class)->findOneBy([
			'id' => $member->getCompanyId(),
			'siteId' => $siteId,
		]);
		if (!$company instanceof B2bCompany) {
			return ['noCompany' => true];
		}
		$companyId = (int) $company->getId();

		return match ($section) {
			'b2b_company' => [
				'company' => $company,
				'member' => $member,
			],
			'b2b_approvals' => [
				'approvals' => $this->entityManager->getRepository(B2bPurchaseApproval::class)->findBy(
					['siteId' => $siteId, 'companyId' => $companyId, 'state' => B2bPurchaseApproval::STATE_PENDING],
					['createdAt' => 'DESC'],
					50,
				),
			],
			'b2b_rfqs' => [
				'rfqs' => $this->entityManager->getRepository(B2bRfq::class)->findBy(
					['siteId' => $siteId, 'companyId' => $companyId],
					['createdAt' => 'DESC'],
					50,
				),
			],
			'b2b_invoices' => [
				'invoices' => $this->entityManager->getRepository(B2bInvoice::class)->findBy(
					['siteId' => $siteId, 'companyId' => $companyId],
					['dueAt' => 'ASC'],
					50,
				),
			],
			default => [],
		};
	}

	public static function sanitizeRelativeUrl(string $url): string
	{
		$trimmed = trim($url);

		return UriHelper::isSafeInternalPath($trimmed) ? $trimmed : '/login';
	}
}
