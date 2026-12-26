/* eslint-disable no-restricted-globals */
import { createPwaRuntime, type PwaRuntimeConfig } from './pwa-runtime';

declare const self: ServiceWorkerGlobalScope & {
	__IIKITI_PWA__?: PwaRuntimeConfig;
};

if (typeof self !== 'undefined' && self.__IIKITI_PWA__) {
	createPwaRuntime(self, self.__IIKITI_PWA__).attach();
}
