<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\ServiceWorker;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\ServiceWorker\ServiceWorkerFragment;
use iikiti\CMS\ServiceWorker\ServiceWorkerScriptContributorInterface;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;

/**
 * Contributes Web Push notification handlers to the core-owned `/sw.js`.
 *
 * `supports()` intentionally checks only plugin activation (not the `enabled`
 * setting or VAPID key presence) so temporarily disabling Web Push never emits
 * a tombstone that could unregister active browser push subscriptions.
 */
final readonly class WebPushServiceWorkerContributor implements ServiceWorkerScriptContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'iikiti-web-push';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 10;
	}

	#[\Override]
	public function supports(Site $site): bool
	{
		return $this->activationChecker->isActiveForSite(WebPushConsentDeclarationProvider::PLUGIN_SLUG, $site);
	}

	#[\Override]
	public function contribute(Site $site): ServiceWorkerFragment
	{
		$js = <<<'JS'
			function urlBase64ToUint8Array(base64String) {
				var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
				var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
				var rawData = atob(base64);
				var outputArray = new Uint8Array(rawData.length);
				for (var i = 0; i < rawData.length; ++i) {
					outputArray[i] = rawData.charCodeAt(i);
				}
				return outputArray;
			}

			self.addEventListener('push', function (event) {
				if (!event.data) {
					return;
				}
				var payload = {};
				try {
					payload = event.data.json();
				} catch (e) {
					payload = { title: 'Notification', body: event.data.text() };
				}
				var title = typeof payload.title === 'string' && payload.title ? payload.title : 'Notification';
				var options = {
					body: typeof payload.body === 'string' ? payload.body : '',
					icon: typeof payload.icon === 'string' ? payload.icon : undefined,
					badge: typeof payload.badge === 'string' ? payload.badge : undefined,
					image: typeof payload.image === 'string' ? payload.image : undefined,
					data: payload.data && typeof payload.data === 'object' ? payload.data : {},
					actions: Array.isArray(payload.actions) ? payload.actions : [],
				};
				if (!options.data.actions && Array.isArray(options.actions)) {
					options.data.actions = options.actions;
				}
				event.waitUntil(self.registration.showNotification(title, options));
			});

			function safeTargetUrl(rawUrl) {
				try {
					var parsed = new URL(typeof rawUrl === 'string' && rawUrl ? rawUrl : '/', self.location.origin);
					if (parsed.protocol === 'https:') {
						return parsed.href;
					}
					if (parsed.protocol === 'http:' && parsed.origin === self.location.origin) {
						return parsed.href;
					}
				} catch (e) {
					// fall closed
				}
				return self.location.origin + '/';
			}

			self.addEventListener('notificationclick', function (event) {
				event.notification.close();
				var data = event.notification.data || {};
				var chosenUrl = data.url;
				if (event.action && Array.isArray(data.actions)) {
					for (var i = 0; i < data.actions.length; i++) {
						if (data.actions[i] && data.actions[i].action === event.action && data.actions[i].url) {
							chosenUrl = data.actions[i].url;
							break;
						}
					}
				}
				var targetUrl = safeTargetUrl(chosenUrl);
				var token = typeof data.click_token === 'string' ? data.click_token : '';

				var tasks = [];
				if (/^[A-Za-z0-9_-]{32,128}$/.test(token)) {
					tasks.push(
						fetch('/_push/click/' + encodeURIComponent(token), {
							method: 'POST',
							keepalive: true,
							credentials: 'same-origin',
						}).catch(function () {})
					);
				}
				tasks.push(self.clients.openWindow(targetUrl));
				event.waitUntil(Promise.all(tasks));
			});

			self.addEventListener('pushsubscriptionchange', function (event) {
				event.waitUntil(
					fetch('/_push/config', { credentials: 'same-origin' })
						.then(function (res) { return res.ok ? res.json() : null; })
						.then(function (cfg) {
							if (!cfg || !cfg.enabled || !cfg.vapidPublicKey) {
								return null;
							}
							return self.registration.pushManager.subscribe({
								userVisibleOnly: true,
								applicationServerKey: urlBase64ToUint8Array(cfg.vapidPublicKey),
							});
						})
						.then(function (sub) {
							if (!sub) {
								return null;
							}
							var json = sub.toJSON();
							return fetch('/_push/subscribe', {
								method: 'POST',
								credentials: 'same-origin',
								headers: { 'Content-Type': 'application/json' },
								body: JSON.stringify({
									endpoint: json.endpoint,
									keys: json.keys,
									preserveTopics: true,
								}),
							});
						})
						.catch(function () {})
				);
			});
			JS;

		return new ServiceWorkerFragment(
			script: $js,
			versionInputs: ['schema' => 1],
			needsFetchHandler: false,
		);
	}
}
