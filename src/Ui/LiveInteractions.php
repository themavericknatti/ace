<?php

declare(strict_types=1);

namespace Ace\Ui;

use InvalidArgumentException;
use RuntimeException;

final class LiveInteractions
{
    private const ASSET_PATH = 'public/assets/js/ace-live.js';

    public static function script(): string
    {
        return <<<'JS'
(function () {
    'use strict';

    var methods = ['get', 'post', 'put', 'patch', 'delete'];
    var historyKey = '__aceLive';
    var navigationSequence = 0;
    var hasUsedNavigation = false;
    var loadingStates = new WeakMap();

    function methodOn(element) {
        if (!element) return null;
        for (var i = 0; i < methods.length; i++) {
            if (element.hasAttribute('data-ace-' + methods[i])) return methods[i];
        }
        return null;
    }

    function methodFor(trigger, form) {
        var method = methodOn(trigger) || methodOn(form);
        if (method) return method;
        if ((trigger && trigger.hasAttribute('data-ace')) || (form && form.hasAttribute('data-ace'))) {
            return ((trigger && trigger.getAttribute('data-ace-method'))
                || (form && form.getAttribute('data-ace-method'))
                || (form && form.method)
                || 'get').toLowerCase();
        }
        if (trigger && trigger.tagName === 'A' && trigger.hasAttribute('data-ace-navigate')) return 'get';
        return null;
    }

    function emit(element, name, detail) {
        element.dispatchEvent(new CustomEvent(name, { bubbles: true, detail: detail }));
    }

    function navigationFor(trigger, method) {
        return !!trigger
            && trigger.tagName === 'A'
            && trigger.hasAttribute('data-ace-navigate')
            && method === 'get';
    }

    function targetSelectorFor(trigger, form) {
        return trigger.getAttribute('data-ace-target')
            || (form && form.getAttribute('data-ace-target'));
    }

    function loadingIndicatorsFor(selector) {
        if (!selector) return [];
        return Array.prototype.slice.call(document.querySelectorAll('[data-ace-loading]'))
            .filter(function (indicator) {
                return indicator.getAttribute('data-ace-loading') === selector;
            })
            .map(function (element) {
                var state = loadingStates.get(element);
                if (!state) {
                    state = { count: 0, wasHidden: element.hidden };
                    loadingStates.set(element, state);
                }
                state.count++;
                element.hidden = false;
                return element;
            });
    }

    function restoreLoadingIndicators(indicators) {
        indicators.forEach(function (indicator) {
            var state = loadingStates.get(indicator);
            if (!state) return;
            state.count--;
            if (state.count === 0) {
                indicator.hidden = state.wasHidden;
                loadingStates.delete(indicator);
            }
        });
    }

    function stateWithNavigation(entry) {
        var state = Object.assign({}, window.history.state || {});
        state[historyKey] = entry;
        return state;
    }

    function rememberCurrentPage(targetSelector) {
        var state = Object.assign({}, window.history.state || {});
        var entry = Object.assign({}, state[historyKey] || {});
        entry.url = window.location.href;
        entry.title = document.title;
        entry.target = entry.target || targetSelector;
        entry.scrollX = window.scrollX;
        entry.scrollY = window.scrollY;
        state[historyKey] = entry;
        window.history.replaceState(state, '', window.location.href);
    }

    function focusNavigationTarget(target) {
        var focusTarget = target.querySelector('[data-ace-focus], h1, [role="heading"]') || target;
        var addedTabIndex = !focusTarget.hasAttribute('tabindex');
        if (addedTabIndex) focusTarget.setAttribute('tabindex', '-1');
        if (typeof focusTarget.focus === 'function') focusTarget.focus({ preventScroll: true });
        if (addedTabIndex) {
            focusTarget.addEventListener('blur', function () {
                focusTarget.removeAttribute('tabindex');
            }, { once: true });
        }
    }

    function updateNavigation(url, title, targetSelector, target, options) {
        if (options && options.restore) {
            document.title = title;
            window.scrollTo(options.scrollX || 0, options.scrollY || 0);
            return;
        }

        try {
            rememberCurrentPage(targetSelector);
            var nextState = stateWithNavigation({
                url: url.href,
                title: title,
                target: targetSelector,
                scrollX: 0,
                scrollY: 0
            });
            if (url.href === window.location.href) {
                window.history.replaceState(nextState, '', url.href);
            } else {
                window.history.pushState(nextState, '', url.href);
            }
        } catch (error) {
            window.location.assign(url.href);
            return;
        }

        document.title = title;
        window.scrollTo(0, 0);
        focusNavigationTarget(target);
    }

    function requestUrl(trigger, form, method) {
        var attribute = 'data-ace-' + method;
        var configured = trigger.getAttribute(attribute);
        if ((configured === null || configured === '') && form) configured = form.getAttribute(attribute);
        if (configured) return configured;
        if (trigger.hasAttribute('formaction') && trigger.formAction) return trigger.formAction;
        if (trigger.href) return trigger.href;
        return form ? form.action : window.location.href;
    }

    function formDataFor(form, submitter) {
        if (!form) return null;
        var data = new FormData(form);
        if (submitter && submitter.name && !data.has(submitter.name)) {
            data.append(submitter.name, submitter.value || '');
        }
        return data;
    }

    function swap(target, body, mode, isHtml) {
        if (!target || mode === 'none' || body === '') return;
        if (mode === 'text' || !isHtml) {
            if (mode === 'text') target.textContent = body;
            return;
        }
        if (mode === 'outer') {
            target.outerHTML = body;
        } else if (['beforeend', 'afterbegin', 'beforebegin', 'afterend'].indexOf(mode) !== -1) {
            target.insertAdjacentHTML(mode, body);
        } else {
            target.innerHTML = body;
        }
    }

    async function send(trigger, form, submitter, navigationOptions) {
        navigationOptions = navigationOptions || {};
        var method = navigationOptions.method || methodFor(trigger, form);
        if (!method || methods.indexOf(method) === -1) return;
        var navigation = navigationOptions.navigation || navigationFor(trigger, method);
        var requestSequence = navigation ? ++navigationSequence : null;

        var confirmation = trigger.getAttribute('data-ace-confirm')
            || (form && form.getAttribute('data-ace-confirm'));
        if (confirmation && !window.confirm(confirmation)) return;

        var selector = navigationOptions.targetSelector || targetSelectorFor(trigger, form);
        var target = null;
        try {
            target = selector ? document.querySelector(selector) : null;
        } catch (error) {
            emit(trigger, 'ace:error', { error: error, target: null });
            if (navigation) window.location.assign(navigationOptions.url || requestUrl(trigger, form, method));
            return;
        }
        if (navigation && !target) {
            window.location.assign(navigationOptions.url || requestUrl(trigger, form, method));
            return;
        }

        var url;
        try {
            url = new URL(navigationOptions.url || requestUrl(trigger, form, method), window.location.href);
            if (url.origin !== window.location.origin) throw new Error('Ace Live only sends same-origin requests.');
        } catch (error) {
            emit(trigger, 'ace:error', { error: error, target: target });
            return;
        }

        var data = formDataFor(form, submitter);
        if (data && method !== 'get' && method !== 'post') data.set('_method', method.toUpperCase());
        if (data && method === 'get') {
            data.forEach(function (value, key) {
                url.searchParams.append(key, value instanceof File ? value.name : String(value));
            });
        }

        var headers = {
            'Accept': 'text/html, */*;q=0.8',
            'X-Ace-Request': 'fragment'
        };
        var csrf = document.querySelector('meta[name="csrf-token"]');
        var token = (csrf && csrf.content) || (data && data.get('csrf_token'));
        if (token) headers['X-CSRF-Token'] = String(token);

        var fetchMethod = method === 'get' || method === 'post' ? method.toUpperCase() : 'POST';
        if (method !== 'get' && method !== 'post') headers['X-HTTP-Method-Override'] = method.toUpperCase();

        var options = {
            method: fetchMethod,
            headers: headers,
            credentials: 'same-origin'
        };
        if (data && method !== 'get') options.body = data;

        var loadingIndicators = loadingIndicatorsFor(selector);
        var previousBusy = trigger.getAttribute('aria-busy');
        var wasDisabled = 'disabled' in trigger ? trigger.disabled : false;
        trigger.setAttribute('aria-busy', 'true');
        if ('disabled' in trigger) trigger.disabled = true;
        if (target) target.setAttribute('aria-busy', 'true');

        emit(trigger, 'ace:before', { method: method.toUpperCase(), url: url.href, target: target });
        try {
            var response = await fetch(url.href, options);
            if (navigation && requestSequence !== navigationSequence) return;
            if (response.redirected) {
                window.location.assign(response.url);
                return;
            }
            var body = response.status === 204 ? '' : await response.text();
            if (!response.ok) {
                var failure = new Error('Ace Live request failed with status ' + response.status + '.');
                failure.response = response;
                failure.body = body;
                throw failure;
            }

            var contentType = response.headers.get('content-type') || '';
            var isHtml = contentType === '' || /(?:text\/html|application\/xhtml\+xml)/i.test(contentType);
            if (navigation && (!isHtml || response.status === 204)) {
                var invalidPage = new Error('Ace Live navigation requires an HTML response.');
                invalidPage.response = response;
                invalidPage.body = body;
                throw invalidPage;
            }
            var responseData = body;
            if (/(?:application\/json|application\/[a-z0-9.+-]+\+json)/i.test(contentType)) {
                try {
                    responseData = JSON.parse(body);
                } catch (error) {
                    responseData = body;
                }
            }
            var mode = trigger.getAttribute('data-ace-swap')
                || (form && form.getAttribute('data-ace-swap'))
                || 'inner';
            if (navigation && requestSequence !== navigationSequence) return;
            swap(target, body, navigation ? 'inner' : mode, isHtml);
            if (navigation) {
                var responseTitle = response.headers.get('X-Ace-Title')
                    || trigger.getAttribute('data-ace-title')
                    || navigationOptions.title
                    || '';
                responseTitle = responseTitle.trim() || document.title;
                updateNavigation(url, responseTitle.trim(), selector, target, navigationOptions);
                hasUsedNavigation = true;
            }
            emit(trigger, 'ace:success', { response: response, body: body, data: responseData, target: target });
        } catch (error) {
            emit(trigger, 'ace:error', {
                error: error,
                response: error.response || null,
                body: error.body || '',
                target: target
            });
            if (navigation && requestSequence === navigationSequence) {
                if (navigationOptions.restore) window.location.reload();
                else window.location.assign(url.href);
            }
        } finally {
            if (previousBusy === null) trigger.removeAttribute('aria-busy');
            else trigger.setAttribute('aria-busy', previousBusy);
            if ('disabled' in trigger) trigger.disabled = wasDisabled;
            if (target) target.removeAttribute('aria-busy');
            restoreLoadingIndicators(loadingIndicators);
            emit(trigger, 'ace:after', { method: method.toUpperCase(), target: target });
        }
    }

    function pollInterval(value) {
        var match = /^\s*(\d+(?:\.\d+)?)\s*(ms|s)?\s*$/i.exec(value || '');
        if (!match) return null;
        var amount = Number(match[1]);
        var interval = match[2] && match[2].toLowerCase() === 's' ? amount * 1000 : amount;
        return interval >= 1000 && interval <= 86400000 ? interval : null;
    }

    function startPolling() {
        document.querySelectorAll('[data-ace-poll]').forEach(function (trigger) {
            var form = trigger.tagName === 'FORM' ? trigger : trigger.form;
            var selector = targetSelectorFor(trigger, form);
            var interval = pollInterval(trigger.getAttribute('data-ace-poll'));
            if (trigger.__acePollTimer !== undefined || !interval || !selector
                || methodFor(trigger, form) !== 'get' || navigationFor(trigger, 'get')) return;

            trigger.__acePollTimer = window.setInterval(function () {
                if (!trigger.isConnected || !trigger.hasAttribute('data-ace-poll')) {
                    window.clearInterval(trigger.__acePollTimer);
                    delete trigger.__acePollTimer;
                    return;
                }
                if (document.hidden || trigger.getAttribute('aria-busy') === 'true') return;

                var target;
                try {
                    target = document.querySelector(selector);
                } catch (error) {
                    return;
                }
                if (target && target.getAttribute('aria-busy') !== 'true') send(trigger, form, null);
            }, interval);
        });
    }

    document.addEventListener('click', function (event) {
        var node = event.target instanceof Element ? event.target : event.target.parentElement;
        var trigger = node && node.closest('a, button, input[type="button"], input[type="submit"]');
        if (!trigger) return;
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (trigger.hasAttribute('download') || (trigger.target && trigger.target !== '_self')) return;
        if (trigger.form && trigger.type !== 'button') return;
        var method = methodFor(trigger, trigger.form);
        if (!method) return;
        if (navigationFor(trigger, method)) {
            var selector = targetSelectorFor(trigger, trigger.form);
            if (!selector) return;
            try {
                var navigationUrl = new URL(requestUrl(trigger, trigger.form, method), window.location.href);
                if (navigationUrl.origin !== window.location.origin) return;
                if (navigationUrl.hash && navigationUrl.origin === window.location.origin
                    && navigationUrl.pathname === window.location.pathname
                    && navigationUrl.search === window.location.search) return;
            } catch (error) {
                return;
            }
        }
        event.preventDefault();
        send(trigger, trigger.form, null);
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var submitter = event.submitter || form;
        if (!methodFor(submitter, form)) return;
        event.preventDefault();
        send(submitter, form, event.submitter || null);
    });

    startPolling();
    if (window.MutationObserver && document.body) {
        new MutationObserver(startPolling).observe(document.body, { childList: true, subtree: true });
    }

    window.addEventListener('popstate', function (event) {
        var entry = event.state && event.state[historyKey];
        if (!entry || !entry.url || !entry.target) {
            if (hasUsedNavigation) window.location.reload();
            return;
        }

        var target;
        try {
            target = document.querySelector(entry.target);
        } catch (error) {
            window.location.reload();
            return;
        }
        if (!target) {
            window.location.reload();
            return;
        }

        hasUsedNavigation = true;
        send(document.documentElement, null, null, {
            method: 'get',
            navigation: true,
            restore: true,
            url: entry.url,
            title: entry.title || document.title,
            targetSelector: entry.target,
            scrollX: entry.scrollX,
            scrollY: entry.scrollY
        });
    });
})();
JS;
    }

    /**
     * Install Ace Live without replacing a project-owned asset by default.
     *
     * @return array{installed: string[], skipped: string[]}
     */
    public static function install(string $projectRoot, bool $force = false): array
    {
        $projectRoot = rtrim($projectRoot, '/\\');
        if ($projectRoot === '' || !is_dir($projectRoot)) {
            throw new InvalidArgumentException('The project root must be an existing directory.');
        }

        $relative = self::ASSET_PATH;
        $destination = $projectRoot . '/' . $relative;
        if (is_link($destination)) {
            throw new RuntimeException("Refusing to install Ace Live through a symbolic link: {$relative}");
        }
        if (is_file($destination) && !$force) {
            return ['installed' => [], 'skipped' => [$relative]];
        }
        if (file_exists($destination) && !is_file($destination)) {
            throw new RuntimeException("A directory already exists where the Ace Live asset should be: {$relative}");
        }

        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create Ace Live asset directory: {$directory}");
        }
        if (file_put_contents($destination, self::script(), LOCK_EX) === false) {
            throw new RuntimeException("Unable to install Ace Live asset: {$relative}");
        }

        return ['installed' => [$relative], 'skipped' => []];
    }
}