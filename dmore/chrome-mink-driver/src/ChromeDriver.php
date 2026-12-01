<?php

namespace DMore\ChromeDriver;

use Behat\Mink\Driver\CoreDriver;
use Behat\Mink\Exception\DriverException;
use Behat\Mink\Exception\ElementNotFoundException;
use Behat\Mink\KeyModifier;
use Symfony\Component\OptionsResolver\OptionsResolver;
use WebSocket\Exception\ExceptionInterface;

class ChromeDriver extends CoreDriver
{
    /**
     * @var ChromeBrowser|null Created when driver started.
     */
    private $browser;

    /**
     * @var ChromePage
     */
    private $page;

    /**
     * @var bool Is driver started.
     */
    private $is_started = false;

    /**
     * @var string
     */
    private $ws_url;

    /**
     * @var string
     */
    private $current_window;

    /**
     * @var string
     */
    private $main_window;

    /**
     * @var HttpClient
     */
    private $http_client;

    /**
     * @var string[]
     */
    private $request_headers = [];

    /**
     * @var string
     */
    private $base_url;

    /**
     * @var string The document node to run xpath queries on.
     * Can either be 'document' or valid javascript for an iframe's javascript
     */
    private $document = 'document';

    /**
     * @var string|null Chrome DevTools Protocol session ID
     *
     * Current iframe's target, when switchToIFrame() can resolve one.
     *
     * Lets runScript() execute inside a cross-origin iframe via
     * Target.attachToTarget.
     *
     * Null means "run in the top-level page" (or, in the same-origin case,
     * switchToIFrame() fell back to contentWindow.document approach).
     */
    private $iframe_session_id = null;

    /**
     * @var int How many milliseconds we should wait for DOM to be ready after each action/transition.
     */
    private $domWaitTimeout;

    /**
     * Default value for $domWaitTimeout.
     *
     * @var int
     */
    public static $domWaitTimeoutDefault = 3000;

    /**
     * Default value for $socketTimeout.
     *
     * @var int
     */
    public static $socketTimeoutDefault = 10;

    /**
     * @var array
     */
    private $options;

    /**
     * ChromeDriver constructor.
     *
     * @param string $api_url
     * @param HttpClient|null $http_client
     * @param string|null $base_url
     * @param array $options
     *
     * @throws \InvalidArgumentException If base_url is empty
     */
    public function __construct(
        private $api_url = 'http://localhost:9222',
        ?HttpClient $http_client = null,
        $base_url = null,
        $options = []
    ) {
        if (empty($base_url)) {
            throw new \InvalidArgumentException("Base URL can not be empty.");
        }
        if ($http_client == null) {
            $http_client = new HttpClient();
        }
        $this->http_client = $http_client;
        $this->base_url = $base_url;
        $this->domWaitTimeout = $options['domWaitTimeout'] ?? self::$domWaitTimeoutDefault;
        $this->options = $options;
    }

    /**
     * Resolve the browser's WebSocket URL and create the browser connection.
     *
     * Deferred until ::start() to not require a running Chrome unless suite
     * actually uses it.
     *
     * @throws \RuntimeException If Chrome version URL fetch fails
     */
    private function createBrowser(): ChromeBrowser
    {
        // Get ws_url from chrome version response.
        $version_url = $this->api_url . '/json/version';
        $version = $this->http_client->get($version_url);
        if ($version) {
            $version = json_decode($version);
            $this->ws_url = $version->webSocketDebuggerUrl;
        } else {
            throw new \RuntimeException(
                sprintf(
                    "Could not fetch version information from %s. Check if Chrome is running. " .
                    "See docs/troubleshooting.md if Chrome crashed unexpectedly." . PHP_EOL .
                    "Response was: %s",
                    $version_url,
                    $version
                )
            );
        }

        $browser = new ChromeBrowser(
            $this->ws_url,
            $this->options['socketTimeout'] ?? self::$socketTimeoutDefault
        );
        $browser->setHttpClient($this->http_client);
        $browser->setHttpUri($this->api_url);

        return $browser;
    }

    /**
     * @throws \RuntimeException If Chrome version URL fetch fails
     */
    public function start(): void
    {
        $this->browser = $this->createBrowser();
        $this->browser->connect();
        $this->main_window = $this->browser->start();
        $this->connectToWindow($this->main_window);
        $this->is_started = true;

        // Only set download options in headless mode
        if (true === $this->browser->isHeadless()) {
            $downloadBehavior = $this->options['downloadBehavior'] ?? 'default';
            $downloadPath = $this->options['downloadPath'] ?? '/tmp/';
            if ($downloadBehavior !== 'default' || rtrim($downloadPath, '/') !== '/tmp') {
                $this->page->send(
                    'Page.setDownloadBehavior',
                    ['behavior' => $downloadBehavior, 'downloadPath' => $downloadPath]
                );
            }
        }

        if (isset($this->options['validateCertificate']) && $this->options['validateCertificate'] === false) {
            $this->page->send('Security.setIgnoreCertificateErrors', ['ignore' => true]);
        }
    }

    /**
     * Flag for whether driver is started.
     *
     * @return bool
     */
    public function isStarted(): bool
    {
        return $this->is_started;
    }

    /**
     * Ensure the driver is started.
     */
    public function ensureStarted(): void
    {
        if (!$this->isStarted()) {
            $this->start();
        }
    }

    /**
     * Stops driver.
     *
     * Once stopped, the driver should be started again before using it again.
     *
     * Calling any action on a stopped driver is an undefined behavior.
     * The only supported method call after stopping a driver is starting it again.
     *
     * Calling stop on a stopped driver is an undefined behavior. Driver
     * implementations are free to handle it silently or to fail with an
     * exception.
     */
    public function stop(): void
    {
        try {
            $this->reset();
            if ($this->page) {
                $this->page->close();
            }
            $this->browser?->close();
        } catch (ExceptionInterface | DriverException) {
        }

        $this->is_started = false;
    }

    /**
     * Resets driver state.
     *
     * This should reset cookies, request headers and basic authentication.
     * When possible, the history should be reset as well, but this is not enforced
     * as some implementations may not be able to reset it without restarting the
     * driver entirely. Consumers requiring a clean history should restart the driver
     * to enforce it.
     *
     * Once reset, the driver should be ready to visit a page.
     *
     * Calling any action before visiting a page is an undefined behavior.
     *
     * The only supported method calls on a fresh driver are
     * - visit()
     * - setRequestHeader()
     * - setBasicAuth()
     * - reset()
     * - stop()
     *
     * Calling reset on a stopped driver is an undefined behavior.
     */
    public function reset(): void
    {
        $this->ensureStarted();
        $this->document = 'document';
        $this->detachIframeSession();

        // If we've hit a connection exception already, do not throw a new
        // handshake exception trying to delete cookies etc.
        try {
            $this->deleteAllCookies();
            $this->closeWindows(
                array_filter(
                    $this->getWindowNames(),
                    fn ($window_id) => $window_id !== $this->main_window
                )
            );
            $this->switchToWindow($this->main_window);
            $this->page->reset();
            if ($this->request_headers !== []) {
                $this->request_headers = [];
                $this->sendRequestHeaders();
            }
        // Ignore teardown failures
        } catch (ExceptionInterface) {
        }
    }

    /**
     * @param list<string> $window_ids
     *
     * @throws DriverException if windows do not close within the timeout
     */
    private function closeWindows(array $window_ids): void
    {
        if ($window_ids === []) {
            // Nothing to do
            return;
        }

        foreach ($window_ids as $id) {
            $this->http_client->get($this->api_url . '/json/close/' . $id);
        }

        // Windows close asynchronously and will still be visible in `getWindowNames()` for a moment
        // after the JSON close command is sent.
        // Using the JSON API here increases the chance that `->reset()` will succeed even if the
        // devtools protocol has crashed or is hanging (e.g. if a page has opened a JS dialog, or
        // failed to load within the timeout).

        // In general, this should take milliseconds, but allow a few seconds for transient slowness.
        // It is unlikely that this timeout needs to be customised.
        $timeout = time() + 3;

        while (true) {
            $open_window_ids = array_map(
                fn ($w) => $w->id,
                json_decode($this->http_client->get($this->api_url . '/json/list'))
            );

            $pending = array_intersect($open_window_ids, $window_ids);

            if ($pending === []) {
                // All the windows we want to close are now closed
                return;
            }

            if (time() > $timeout) {
                throw new DriverException(
                    'Timed out waiting to close windows: ' . implode(', ', $pending)
                );
            }

            usleep(5000);
        }
    }

    /**
     * Visit specified URL.
     *
     * @param string $url
     *   URL of the page
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function visit($url): void
    {
        $this->ensureStarted();
        $this->page->visit($url);
        $this->document = 'document';
        $this->detachIframeSession();
        $this->page->waitForLoad();
        $this->waitForDom();
    }

    /**
     * Returns current URL address.
     *
     * Will be URL of top-level page even when an iframe is selected.
     *
     * @return string
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function getCurrentUrl(): string
    {
        $this->waitForDom();
        return $this->evaluateScriptInTopLevelPage('window.location.href');
    }

    /**
     * Reloads current page.
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function reload(): void
    {
        $this->page->reload();
        $this->page->waitForLoad();
    }

    /**
     * Moves browser forward 1 page.
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function forward(): void
    {
        $this->runScript('window.history.forward()');
        $this->waitForDom();
        $this->page->waitForLoad();
    }

    /**
     * Moves browser backward 1 page.
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function back(): void
    {
        $this->runScript('window.history.back()');
        $this->waitForDom();
        $this->page->waitForLoad();
    }

    /**
     * {@inheritdoc}
     */
    public function setBasicAuth($user, $password): void
    {
        $this->ensureStarted();
        if ($user === false) {
            $this->unsetRequestHeader('Authorization');
        } else {
            $this->setRequestHeader('Authorization', 'Basic ' . base64_encode($user . ':' . $password));
        }
    }

    /**
     * {@inheritdoc}
     */
    public function switchToWindow($name = null): void
    {
        $this->detachIframeSession();
        if (null === $name) {
            $this->connectToWindow($this->main_window);
        } else {
            foreach ($this->browser->getTabs() as $tab) {
                if ($tab['targetId'] == $name || $tab['title'] == $name) {
                    $this->connectToWindow($tab['targetId']);
                    return;
                }
            }
            throw new DriverException("Couldn't find window {$name}");
        }
    }

    /**
     * Detach from the selected cross-origin iframe's CDP session, if there is one.
     */
    private function detachIframeSession(): void
    {
        $session_id = $this->iframe_session_id;
        $this->iframe_session_id = null;
        if ($session_id === null) {
            return;
        }
        try {
            $this->page->send('Target.detachFromTarget', ['sessionId' => $session_id]);
        } catch (\Exception $exception) {
            // The target may already be gone (eg the iframe navigated or the connection closed).
        }
    }

    /**
     * The position of the selected cross-origin iframe within the top-level page's viewport.
     *
     * Mouse events are dispatched to the top-level page, but coordinates measured from inside a cross-origin iframe
     * (which has its own CDP session) are relative to the iframe's viewport. Same-origin iframes are accounted for in
     * the scripts that measure the element, as they can walk up through frameElement.
     *
     * @return array{0: float, 1: float}
     */
    private function getCrossOriginIframeOffset(): array
    {
        if ($this->iframe_session_id === null) {
            return [0, 0];
        }
        // window.active_iframe is defined in the top-level page, not in the iframe's own session.
        return $this->evaluateScriptInTopLevelPage(
            '[window.active_iframe.getBoundingClientRect().left + window.active_iframe.clientLeft,'
            . ' window.active_iframe.getBoundingClientRect().top + window.active_iframe.clientTop]'
        );
    }

    /**
     * Evaluate a script in the top-level page, even if a cross-origin iframe (with its own CDP session) is selected.
     */
    private function evaluateScriptInTopLevelPage(string $script)
    {
        $session_id = $this->iframe_session_id;
        $this->iframe_session_id = null;
        try {
            return $this->evaluateScriptInContext($script, false);
        } finally {
            $this->iframe_session_id = $session_id;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function switchToIFrame($name = null): void
    {
        $this->detachIframeSession();
        if ($name == null) {
            $this->document = 'document';
        } else {
            $xpath = "//IFRAME[@id='{$name}' or @name='{$name}']";
            $script = <<<JS
        window.active_iframe = document.evaluate("{$xpath}", {$this->document}.body).iterateNext();
        window.active_iframe != null;
JS;

            if (!$this->evaluateScriptInContext($script, false)) {
                throw new DriverException("No frame with id or name '{$name}' was found.");
            }
            $this->document = "window.active_iframe.contentWindow.document";

            // Try to obtain Chrome DevTools Protocol session for iframe via
            // Target.attachToTarget in cross-origin iframes.
            $src = $this->evaluateScriptInContext('window.active_iframe.src', false);
            if (!empty($src)) {
                $targets = $this->page->send('Target.getTargets')['targetInfos'] ?? [];
                foreach ($targets as $target) {
                    if (($target['type'] ?? null) === 'iframe' && ($target['url'] ?? null) === $src) {
                        $attached = $this->page->send('Target.attachToTarget', [
                            'targetId' => $target['targetId'],
                            'flatten' => true,
                        ]);
                        $this->iframe_session_id = $attached['sessionId'] ?? null;
                        if ($this->iframe_session_id !== null) {
                            $this->page->send('Runtime.enable', [], $this->iframe_session_id);
                            usleep(300000);
                        }
                        break;
                    }
                }
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function setRequestHeader($name, $value): void
    {
        $this->ensureStarted();
        $this->request_headers[$name] = $value;
        $this->sendRequestHeaders();
    }

    /**
     * @param $name
     */
    public function unsetRequestHeader($name): void
    {
        if (array_key_exists($name, $this->request_headers)) {
            unset($this->request_headers[$name]);
            $this->sendRequestHeaders();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getResponseHeaders(): array
    {
        return $this->page->getResponse()['headers'];
    }

    /**
     * Sets cookie.
     *
     * @param string $name
     * @param string $value
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function setCookie($name, $value = null): void
    {
        if ($value === null) {
            foreach ($this->page->send('Network.getAllCookies')['cookies'] as $cookie) {
                if ($cookie['name'] == $name) {
                    if ($this->browser->getVersion() >= 63) {
                        $parameters = ['name' => $name, 'url' => 'http://' . $cookie['domain'] . $cookie['path']];
                        $this->page->send('Network.deleteCookies', $parameters);
                    } else {
                        $parameters = ['cookieName' => $name, 'url' => 'http://' . $cookie['domain'] . $cookie['path']];
                        $this->page->send('Network.deleteCookie', $parameters);
                    }
                }
            }
        } else {
            $url = $this->base_url . '/';
            $value = rawurlencode($value);
            $this->page->send('Network.setCookie', ['url' => $url, 'name' => $name, 'value' => $value]);
        }
    }

    /**
     * Returns cookie by name.
     *
     * @param string $name
     *
     * @return string|null
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function getCookie($name): ?string
    {
        $result = $this->page->send('Network.getCookies');

        foreach ($result['cookies'] as $cookie) {
            if ($cookie['name'] == $name) {
                return rawurldecode($cookie['value']);
            }
        }
        return null;
    }

    /**
     * Returns all cookies.
     *
     * @return array
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function getCookies(): array
    {
        $result = $this->page->send('Network.getCookies');

        return $result['cookies'];
    }

    /**
     * {@inheritdoc}
     */
    public function getStatusCode(): int
    {
        return $this->page->getResponse()['status'];
    }

    /**
     * Returns last response content.
     *
     * @return string
     *
     * @throws \Behat\Mink\Exception\DriverException
     *  When the operation cannot be done
     */
    public function getContent(): string
    {
        try {
            return $this->getHtml('//html');
        } catch (ElementNotFoundException) {
            return '';
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getScreenshot(): string
    {
        $screenshot = $this->page->send(
            'Page.captureScreenshot'
        );
        return base64_decode($screenshot['data']);
    }

    /**
     * Capture a screenshot of the entire page.
     *
     * @return string screenshot of MIME type image/* depending
     *                on driver (e.g., image/png, image/jpeg)
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function getFullPageScreenshot(): string
    {
        $metrics = $this->page->send('Page.getLayoutMetrics');
        $width = ceil($metrics['contentSize']['width']);
        $height = ceil($metrics['contentSize']['height']);

        // Overwrite clip for full page at all times.
        $clip = ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height, 'scale' => 1];
        $this->page->send(
            'Emulation.setDeviceMetricsOverride',
            ['mobile' => false, 'deviceScaleFactor' => 1, 'width' => $width, 'height' => $height,]
        );

        try {
            $screenshot = $this->page->send('Page.captureScreenshot', ['clip' => $clip]);
        } finally {
            $this->page->send('Emulation.clearDeviceMetricsOverride');
        }
        return base64_decode($screenshot['data']);
    }

    /**
     * {@inheritdoc}
     */
    public function getWindowNames(): array
    {
        $names = [];
        $tabs = (array)$this->browser->getTabs();
        foreach ($tabs as $tab) {
            $names[] = $tab['targetId'];
        }
        return $names;
    }

    /**
     * Return the name of the currently active window.
     *
     * @return string the name of the current window
     *
     * @throws \Behat\Mink\Exception\DriverException
     *   When the operation cannot be done
     */
    public function getWindowName(): string
    {
        return $this->current_window;
    }

    /**
     * {@inheritdoc}
     */
    public function getCurrentWindow(): string
    {
        return $this->current_window;
    }

    /**
     * Finds elements with specified XPath query.
     *
     * @param string $xpath
     * @return string[] The XPath of the matched elements
     * @throws ElementNotFoundException
     */
    protected function findElementXpaths($xpath): array
    {
        $this->waitForDom();
        $expression = $this->getXpathExpression($xpath);
        $expression .= <<<JS
    function getPathTo(element) {
        if (typeof element.id == 'string' && element.id != '' && document.getElementById(element.id) === element) {
            return '//' + element.tagName + '[@id="'+element.id+'"]';
        }
        if (element === {$this->getDocumentExpression()}.body ||
            element === {$this->getDocumentExpression()}.head ||
            element === {$this->getDocumentExpression()}.documentElement
        ) {
            return '//' + element.tagName;
        }

        var ix = 0;
        var siblings = element.parentNode.childNodes;
        for (var i = 0; i < siblings.length; i++) {
            var sibling = siblings[i];
            if (sibling === element)
                return getPathTo(element.parentNode) + '/' + element.tagName + '[' + (ix + 1) + ']';
            if (sibling.nodeType===1 && sibling.tagName===element.tagName)
                ix++;
        }
    }
    var result = [];
    while (element = xpath_result.iterateNext()) {
        result.push(getPathTo(element));
    };
    result
JS;

        $values = $this->evaluateScriptInContext($expression, false);

        // Cannot XPath directly into an SVG, workaround is to select the element from the result of the original XPath.
        foreach ($values as $key => $value) {
            if (stripos($value, 'svg[') !== false) {
                $values[$key] = sprintf('(%s)[%d]', $xpath, $key + 1);
            }
        }

        return $values;
    }

    /**
     * Returns element's tag name by it's XPath query.
     *
     * @param string $xpath
     * @return string
     * @throws ElementNotFoundException
     */
    public function getTagName($xpath): string
    {
        return $this->getElementProperty($xpath, 'tagName');
    }

    /**
     * Returns element's text by it's XPath query.
     *
     * @param string $xpath
     * @return string
     * @throws ElementNotFoundException
     */
    public function getText($xpath): string
    {
        $text = $this->getElementProperty($xpath, 'innerText');
        return trim(preg_replace('/\s+/u', ' ', $text), ' ');
    }

    /**
     * {@inheritdoc}
     */
    public function getHtml($xpath): string
    {
        return $this->getElementProperty($xpath, 'innerHTML');
    }

    /**
     * {@inheritdoc}
     */
    public function getOuterHtml($xpath): string
    {
        return $this->getElementProperty($xpath, 'outerHTML');
    }

    /**
     * {@inheritdoc}
     */
    public function getAttribute($xpath, $name): ?string
    {
        $name = addslashes($name);
        return $this->getElementProperty($xpath, "getAttribute('{$name}');");
    }

    /**
     * {@inheritdoc}
     */
    public function getValue($xpath): string|bool|array|null
    {
        $expression = $this->getXpathExpression($xpath);
        $expression .= <<<JS
    element = xpath_result.iterateNext();
    var value = null

    if (element.tagName == 'INPUT' && element.type == 'checkbox') {
        value = element.checked ? element.value : null;
    } else if (element.tagName == 'INPUT' && element.type == 'radio') {
        var name = element.getAttribute('name');
        if (name) {
            var fields = window.document.getElementsByName(name),
                i, l = fields.length;
            for (i = 0; i < l; i++) {
                var field = fields.item(i);
                if (field.form === element.form && field.checked) {
                    value = field.value;
                    break;
                }
            }
        }
    } else if (element.tagName == 'SELECT' && element.multiple) {
        value = []
        for (var i = 0; i < element.options.length; i++) {
            if (element.options[i].selected) {
                value.push(element.options[i].value);
            }
        }
    } else {
        value = element.value;
    }
    value
JS;

        return $this->evaluateScriptInContext($expression, false);
    }

    /**
     * @param $xpath
     * @throws ElementNotFoundException
     */
    protected function isTextTypeInput($xpath): bool
    {
        // See ChromeDriverInputEventsTest for list of all W3C input types and rationale for which we count as `text`
        // Note that any unknown type (e.g. `<input type=made_up>`) is already coalesced by the browser so Chrome will
        // return `element.type === 'text'` for these elements.
        $is_text_field = <<<'JS'
            (
                element.tagName == 'INPUT'
                && ['text', 'search', 'tel', 'url', 'email', 'password', 'number'].includes(element.type)
            )
            || (element.tagName == 'TEXTAREA')
            || (element.hasAttribute('contenteditable') && element.getAttribute('contenteditable') != 'false')
            JS;

        return (bool) $this->runScriptOnXpathElement($xpath, $is_text_field);
    }

    /**
     * {@inheritdoc}
     */
    public function setValue($xpath, $value): void
    {
        if ($this->isTextTypeInput($xpath)) {
            $this->setTextTypeValue($xpath, $value);
        } else {
            $this->setNonTextTypeValue($xpath, $value);
        }
    }

    /**
     * @param $xpath
     * @param $value
     * @return void
     * @throws DriverException
     * @throws ElementNotFoundException
     * @throws \Behat\Mink\Exception\UnsupportedDriverActionException
     */
    protected function setTextTypeValue($xpath, $value): void
    {
        if (\is_array($value) || \is_bool($value)) {
            throw new DriverException('Textual and file form fields don\'t support array or boolean values');
        }

        if (\is_null($value)) {
            throw new DriverException('Textual and file form fields don\'t support null values');
        }

        $current_value = $this->getValue($xpath);
        $script = 'if (element.offsetParent !== null)  { element.focus(); return true; } else { return false;  }';
        if (!$this->runScriptOnXpathElement($xpath, $script)) {
            throw new DriverException('Element is not visible and can not be focused');
        }

        // Remove the current value if present (nb an empty contenteditable returns `null` as current value)
        for ($i = 0; $i < strlen($current_value ?? ''); $i++) {
            // Press backspace.
            $this->keyDown($xpath, 8);
            $this->keyUp($xpath, 8);
            // Press delete.
            $this->keyDown($xpath, 46);
            $this->keyUp($xpath, 46);
        }

        // Then add the new value.
        for ($i = 0; $i < mb_strlen($value); $i++) {
            $char = mb_substr($value, $i, 1);
            if ($char === "\n") {
                // Convert newline character to the Enter key.
                $char = 13;
            } elseif ($char === "\t") {
                // Convert tab character to the Tab key.
                $char = 9;
            }
            $this->keyDown($xpath, $char);
            $this->keyUp($xpath, $char);
        }
        usleep(5000);

        try {
            // Remove the focus from the element if the field still has focus, in order to trigger the change event
            // if the element supports it.
            //
            // By doing this instead of simply triggering the change event for the given xpath we ensure that:
            // a) the change event will not be triggered twice for the same element if it has lost focus in the meantime
            //    (e.g. if the original input element has custom javascript behaviour that focuses another control
            //    during data entry, such as an autocomplete / typeahead).
            // b) the change event will not be triggered for contenteditable elements (which do not natively fire
            //    `change`).
            // c) the change event will bubble up the document the same as native change events.
            //
            // If the element has lost focus already then there is nothing to do as this will already have caused
            // the triggering of the change event for that element and/or we assume that clientside code that focused
            // an alternate element has taken responsibility for triggering events on input / change.
            $this->runScriptOnXpathElement($xpath, 'if (element === document.activeElement) {element.blur();}');
        } catch (ElementNotFoundException) {
            // Ignore, sometimes input elements can get removed from a document after they are modified.
            // For example, editing a title inline and sending a newline character at the end
            // which submits the inline edit and saves the changes.
        }
    }

    /**
     * @param  $xpath
     * @param  $value
     * @throws ElementNotFoundException
     * @throws \Exception
     */
    private function setNonTextTypeValue($xpath, $value): void
    {
        $fieldType = $this->getElementProperty($xpath, 'type');

        if (!\is_string($value) && in_array($fieldType, ['file', 'radio'])) {
            throw new DriverException('Only string values can be used for a ' . $fieldType . ' input.');
        }

        if (!\is_bool($value) && in_array($fieldType, ['checkbox'])) {
            throw new DriverException('Boolean values must be used for a ' . $fieldType . ' element.');
        }

        if (\is_bool($value) && in_array($fieldType, ['select', 'select-one', 'submit', 'color', 'date', 'time'])) {
            throw new DriverException('Boolean values cannot be used for a ' . $fieldType . ' element.');
        }

        if ($value === [] && in_array($fieldType, ['color', 'date', 'time'])) {
            throw new DriverException(sprintf('Empty array value cannot be used for a "%s" element.', $fieldType));
        }

        if (in_array($fieldType, ['submit', 'image', 'button', 'reset'])) {
            throw new DriverException(sprintf('Cannot set value on "%s" element.', $xpath));
        }

        if (\is_null($value)) {
            throw new DriverException('Non-text fields don\'t support null values');
        }

        $json_value = is_numeric($value) ? $value : json_encode($value);
        $expression = <<<JS
    var expected_value = $json_value;
    var result = 0;
    var trigger_change = true;
    var change_element = element;
    var last_value = element.value;
    element.scrollIntoViewIfNeeded();
    element.focus();
    if (element.tagName == 'INPUT' && element.type == 'radio') {
        var name = element.name
        var fields = window.document.getElementsByName(name),
            i, l = fields.length;
        for (i = 0; i < l; i++) {
            var field = fields.item(i);
            if (field.form === element.form) {
                if (field.value == expected_value) {
                    // Do not set `checked` before clicking: a radio that is already
                    // checked produces no state transition on click, so the browser
                    // fires no native `change` event. click() alone both checks the
                    // radio and dispatches a real `change` on the correct element.
                    field.click();
                    change_element = field;
                } else {
                    field.checked = false;
                }
            }
        }
        // click() above fires a native `change` on the correct element, so the
        // synthesised dispatch below (needed for other input types) is redundant.
        trigger_change = false;
    } else if (element.tagName == 'INPUT' && element.type == 'checkbox') {
        if (element.checked != expected_value) {
            element.click();
        }
        trigger_change = false;
    } else if (element.tagName == 'SELECT') {
        if (element.multiple && typeof expected_value != 'object') {
            expected_value = [expected_value]
        }
        for (var i = 0; i < element.options.length; i++) {
            if ((element.multiple && expected_value.includes(element.options[i].value))
                || element.options[i].value == expected_value) {
                element.options[i].selected = true;
            } else {
                element.options[i].selected = false;
            }
        }
    } else if (element.tagName == 'INPUT' && element.type == 'file') {
    } else {
        element.value = expected_value
    }
    if (trigger_change) {
        var event = new Event("change", { bubbles: true });
        // React 15
        event.simulated = true;
        // React 16
        var tracker = change_element._valueTracker;
        if (tracker) {
            tracker.setValue(last_value);
        }
        change_element.dispatchEvent(event);
    }
    element.blur();
    null
JS;

        $this->runScriptOnXpathElement($xpath, $expression);
    }

    /**
     * {@inheritdoc}
     */
    public function check($xpath): void
    {
        $this->expectCheckbox($xpath);
        $this->setValue($xpath, true);
    }

    /**
     * {@inheritdoc}
     */
    public function uncheck($xpath): void
    {
        $this->expectCheckbox($xpath);
        $this->setValue($xpath, false);
    }

    /**
     * {@inheritdoc}
     */
    public function isChecked($xpath): bool
    {
        return $this->getElementProperty($xpath, 'checked');
    }

    /**
     * {@inheritdoc}
     */
    public function selectOption($xpath, $value, $multiple = false): void
    {
        $this->expectSelectOrRadio($xpath);
        if ($multiple) {
            $value = array_merge((array)$value, $this->getValue($xpath));
        }
        $this->setValue($xpath, $value);
    }

    /**
     * {@inheritdoc}
     */
    public function click($xpath): void
    {
        $this->mouseOver($xpath);

        if ($this->runScriptOnXpathElement($xpath, 'element.tagName == "OPTION"')) {
            $this->setValue($xpath . '/ancestor::select[1]', $this->runScriptOnXpathElement($xpath, 'element.value'));
        } else {
            $escaped = addslashes($xpath);
            $script = <<<JS
(function() {
    var frame_x = 0, frame_y = 0, frame = element.ownerDocument.defaultView.frameElement;
    while (frame) {
        var frame_rect = frame.getBoundingClientRect();
        frame_x += frame_rect.left + frame.clientLeft;
        frame_y += frame_rect.top + frame.clientTop;
        frame = frame.ownerDocument.defaultView.frameElement;
    }
    var rect = element.getBoundingClientRect();
    var initialX = Math.ceil(rect.left);
    var initialY = Math.ceil(rect.top);
    var maxX = Math.floor(rect.left + rect.width);
    var maxY = Math.floor(rect.top + rect.height);
    var midX = Math.floor((initialX + maxX) / 2);
    var midY = Math.floor((initialY + maxY) / 2);
    for (x = midX; x >= initialX; x--) {
        for (y = midY; y >= initialY; y--) {
            var pointElement = element.ownerDocument.elementFromPoint(x, y);
            if (element === pointElement || element.contains(pointElement)) {
                return [x + frame_x, y + frame_y];
            }
        }
    }
    element.click();
    return null;
})();
JS;

            $result = $this->runScriptOnXpathElement($xpath, $script);

            if ($result !== null) {
                [$offset_left, $offset_top] = $this->getCrossOriginIframeOffset();
                $left = $result[0] + $offset_left;
                $top = $result[1] + $offset_top;
                $this->page->send('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => $left, 'y' => $top]);

                $parameters = [
                    'type' => 'mousePressed',
                    'x' => $left,
                    'y' => $top,
                    'button' => 'left',
                    'clickCount' => 1,
                ];
                $this->page->send('Input.dispatchMouseEvent', $parameters);
                $parameters = [
                    'type' => 'mouseReleased',
                    'x' => $left,
                    'y' => $top,
                    'button' => 'left',
                    'clickCount' => 1,
                ];
                $this->page->send('Input.dispatchMouseEvent', $parameters);
            }
            usleep(50000);
            $this->waitForDom();
        }
    }

    /**
     * {@inheritdoc}
     *
     * @throws DriverException
     * @throws ElementNotFoundException
     */
    public function attachFile($xpath, $path): void
    {
        if (!file_exists($path)) {
            throw new DriverException("ChromeDriver was unable to find file '{$path}' to attach it.");
        }

        $script = <<<JS
    if (element == undefined || element.tagName != 'INPUT' || element.type != 'file') {
        throw new Error("Element not found");
    }
    element.name
JS;

        $name = $this->runScriptOnXpathElement($xpath, $script, 'file input');
        $parameters = [
            'pierce' => $this->document !== 'document',
        ];
        foreach ($this->page->send('DOM.getFlattenedDocument', $parameters)['nodes'] as $element) {
            if (!empty($element['attributes'])) {
                $num_attributes = count($element['attributes']);
                for ($key = 0; $key < $num_attributes; $key += 2) {
                    if ($element['attributes'][$key] == 'name' && $element['attributes'][$key + 1] == $name) {
                        $this->page->send(
                            'DOM.setFileInputFiles',
                            ['nodeId' => $element['nodeId'], 'files' => (array)$path]
                        );
                        return;
                    }
                }
            }
        }

        throw new ElementNotFoundException($this, 'file', 'xpath', $xpath);
    }

    /**
     * {@inheritdoc}
     */
    public function doubleClick($xpath): void
    {
        $this->click($xpath);
        $this->triggerMouseEvent($xpath, 'dblclick');
    }

    /**
     * {@inheritdoc}
     */
    public function rightClick($xpath): void
    {
        $this->mouseOver($xpath);
        $this->triggerEvent($xpath, 'contextmenu');
    }

    /**
     * {@inheritdoc}
     */
    public function isVisible($xpath): bool
    {
        $script = <<<JS
    if (element.tagName == 'OPTION') {
        element = element.closest('select');
    }
    if (!(element.offsetHeight > 0 || element.offsetParent != null)) {
        return false;
    }
    element.scrollIntoViewIfNeeded();
    var rec = element.getBoundingClientRect();

    return !(rec.right < 0 || rec.bottom < 0 || window.getComputedStyle(element).visibility == "hidden");
JS;

        return $this->runScriptOnXpathElement($xpath, $script);
    }

    /**
     * {@inheritdoc}
     */
    public function isSelected($xpath): bool
    {
        return $this->runScriptOnXpathElement($xpath, '!!element.selected', 'select');
    }

    /**
     * {@inheritdoc}
     */
    public function mouseOver($xpath): void
    {
        $this->runScriptOnXpathElement($xpath, 'element.scrollIntoViewIfNeeded()');
        [$left, $top] = $this->getCoordinatesForXpath($xpath);
        $this->page->send('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => $left + 1, 'y' => $top + 1]);
    }

    /**
     * {@inheritdoc}
     */
    public function focus($xpath): void
    {
        $this->triggerEvent($xpath, 'focus');
    }

    /**
     * {@inheritdoc}
     */
    public function blur($xpath): void
    {
        $this->triggerEvent($xpath, 'blur');
    }

    /**
     * {@inheritdoc}
     */
    public function keyPress($xpath, $char, $modifier = null): void
    {
        $this->triggerKeyboardEvent($xpath, $char, $modifier, 'char');
    }

    /**
     * {@inheritdoc}
     */
    public function keyDown($xpath, $char, $modifier = null): void
    {
        $this->triggerKeyboardEvent($xpath, $char, $modifier, 'keyDown');
    }

    /**
     * {@inheritdoc}
     */
    public function keyUp($xpath, $char, $modifier = null): void
    {
        $this->triggerKeyboardEvent($xpath, $char, $modifier, 'keyUp');
    }

    /**
     * {@inheritdoc}
     */
    public function dragTo($sourceXpath, $destinationXpath): void
    {
        [$left, $top] = $this->getCoordinatesForXpath($sourceXpath);
        $this->page->send('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => $left + 1, 'y' => $top + 1]);
        $parameters = ['type' => 'mousePressed', 'x' => $left + 1, 'y' => $top + 1, 'button' => 'left'];
        $this->page->send('Input.dispatchMouseEvent', $parameters);

        [$left, $top] = $this->getCoordinatesForXpath($destinationXpath);
        $this->page->send('Input.dispatchMouseEvent', ['type' => 'mouseMoved', 'x' => $left + 1, 'y' => $top + 1]);
        $parameters = ['type' => 'mouseReleased', 'x' => $left + 1, 'y' => $top + 1, 'button' => 'left'];
        $this->page->send('Input.dispatchMouseEvent', $parameters);
    }

    /**
     * {@inheritdoc}
     */
    public function executeScript($script): void
    {
        $this->evaluateScript($script);
    }

    /**
     * {@inheritdoc}
     */
    public function evaluateScript($script): mixed
    {
        return $this->evaluateScriptInContext($script, $this->isSameOriginIframeSelected());
    }

    /**
     * Whether a same-origin iframe is selected, which shares the main window's CDP session.
     *
     * Cross-origin iframes have their own session instead, which runScript() targets directly.
     */
    private function isSameOriginIframeSelected(): bool
    {
        return $this->iframe_session_id === null && $this->document !== 'document';
    }

    /**
     * Evaluates a script, in either main window or selected same-origin iframe.
     *
     * Internal callers generate scripts that refer to $this->document / window.active_iframe from the main window,
     * and so must not run in the iframe context. Scripts provided through the Mink API should.
     */
    private function evaluateScriptInContext(string $script, bool $in_iframe)
    {
        if (str_starts_with($script, 'function')) {
            $script = '(' . $script . ')';
            if (str_ends_with($script, ';)')) {
                $script = substr($script, 0, -2) . ')';
            }
        }

        $expression = $in_iframe
            ? 'window.active_iframe.contentWindow.eval(' . json_encode($script) . ')'
            : $script;
        $result = $this->runScript($expression)['result'];

        if (array_key_exists('subtype', $result) && $result['subtype'] === 'error') {
            if ($result['className'] === 'SyntaxError' && str_contains($result['description'], 'Illegal return')) {
                return $this->evaluateScriptInContext('(function() {' . $script . '}());', $in_iframe);
            }
            if (
                preg_match('/Cannot read property .document. of null/', $result['description']) === 1
                || str_contains($result['description'], "of null (reading 'document')")
                || ($in_iframe && str_contains($result['description'], "of null (reading 'eval')"))
            ) {
                throw new NoSuchFrameException('The iframe no longer exists');
            }
            throw new DriverException($result['description']);
        }

        if ($result['type'] == 'object' && array_key_exists('subtype', $result)) {
            if ($result['subtype'] == 'null') {
                return null;
            } elseif ($result['subtype'] == 'array' && $result['className'] == 'Array' && $result['objectId']) {
                return $this->fetchObjectProperties($result);
            } else {
                return [];
            }
        } elseif ($result['type'] == 'object' && $result['className'] == 'Object') {
            return $this->fetchObjectProperties($result);
        } elseif ($result['type'] == 'undefined') {
            return null;
        }

        if (!array_key_exists('value', $result)) {
            return null;
        }

        return $result['value'];
    }

    /**
     * {@inheritdoc}
     */
    public function wait($timeout, $condition): bool
    {
        $max_iterations = ceil($timeout / 10);
        $iterations = 0;

        do {
            $result = $this->evaluateScript($condition);
            if ($result || $iterations++ == $max_iterations) {
                break;
            }
            usleep(10000);
        } while (!$this->page->hasJavascriptDialog());
        return (bool)$result;
    }

    /**
     * {@inheritdoc}
     */
    public function resizeWindow($width, $height, $name = null): void
    {
        $this->setVisibleSize($width, $height);
        $this->evaluateScriptInContext("window.outerWidth = $width;window.outerHeight = $height;", false);
    }

    /**
     * Sets the browser window size.
     *
     * @param int $width Set the window width, measured in pixels
     * @param int $height Set the window height, measured in pixels
     */
    public function setVisibleSize($width, $height): void
    {
        $this->page->send(
            'Emulation.setDeviceMetricsOverride',
            [
                'width' => $width,
                'height' => $height,
                'deviceScaleFactor' => 0,
                'mobile' => false,
                'fitWindow' => false,
            ]
        );
        $this->page->send(
            'Emulation.setVisibleSize',
            [
                'width' => $width,
                'height' => $height,
            ]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function maximizeWindow($name = null): void
    {
        if (true === $this->browser->isHeadless()) {
            [$width, $height] = $this->evaluateScriptInContext('[screen.width, screen.height]', false);
            $this->setVisibleSize($width, $height);
        } else {
            $this->page->send('Browser.setWindowBounds', ['windowId' => 1, 'bounds' => ['windowState' => 'maximized']]);
        }
        $this->evaluateScriptInContext("window.outerWidth = screen.width;window.outerHeight = screen.height;", false);
    }

    /**
     * {@inheritdoc}
     */
    public function submitForm($xpath): void
    {
        $this->runScriptOnXpathElement($xpath, 'element.submit()', 'form');
    }

    public function acceptAlert($text = ''): void
    {
        $this->page->send('Page.handleJavaScriptDialog', ['accept' => true, 'promptText' => $text]);
        $this->waitForDom();
    }

    public function dismissAlert(): void
    {
        $this->page->send('Page.handleJavaScriptDialog', ['accept' => false]);
        $this->waitForDom();
    }

    /**
     * Get all console messages since start or last clear.
     *
     * @return array
     */
    public function getConsoleMessages(): array
    {
        return $this->page->getConsoleMessages();
    }

    /**
     * Clear the console messages.
     */
    public function clearConsoleMessages(): void
    {
        $this->page->clearConsoleMessages();
    }

    /**
     * Clear browser cookies.
     */
    protected function deleteAllCookies(): void
    {
        $this->page->send('Network.clearBrowserCookies');
    }

    /**
     * @param  $xpath
     * @return string
     */
    protected function getXpathExpression($xpath): string
    {
        $xpath = addslashes($xpath);
        $xpath = str_replace("\n", '\\n', $xpath);
        // phpcs:ignore Generic.Files.LineLength
        return "var xpath_result = document.evaluate(\"{$xpath}\", {$this->getDocumentExpression()}, null, XPathResult.ORDERED_NODE_ITERATOR_TYPE);";
    }

    protected function getElementProperty($xpath, $property): mixed
    {
        return $this->runScriptOnXpathElement($xpath, 'element.' . $property);
    }

    /**
     * @param  $xpath
     * @throws \Behat\Mink\Exception\ElementNotFoundException
     */
    protected function expectSelectOrRadio($xpath): void
    {
        $script = <<<JS
    element.tagName == 'SELECT' || (element.tagName == 'INPUT' && element.type == 'radio')
JS;
        if (!$this->runScriptOnXpathElement($xpath, $script)) {
            throw new ElementNotFoundException($this, 'select or radio', 'xpath', $xpath);
        }
    }

    /**
     * @param  $xpath
     * @throws \Behat\Mink\Exception\ElementNotFoundException
     */
    protected function expectCheckbox($xpath): void
    {
        $script = <<<JS
    element.tagName == 'INPUT' && element.type == 'checkbox'
JS;
        if (!$this->runScriptOnXpathElement($xpath, $script)) {
            throw new ElementNotFoundException($this, 'checkbox', 'xpath', $xpath);
        }
    }

    /**
     * @param  $xpath
     * @param  $event
     * @throws \Behat\Mink\Exception\ElementNotFoundException
     */
    protected function triggerMouseEvent($xpath, $event): void
    {
        $script = <<<JS
    if (element) {
        element.dispatchEvent(new MouseEvent('$event', { bubbles: true }));
    }
    element != null
JS;

        $this->runScriptOnXpathElement($xpath, $script);
    }

    /**
     * @param  $xpath
     * @param  $event
     * @throws \Behat\Mink\Exception\ElementNotFoundException
     */
    protected function triggerEvent($xpath, $event): void
    {
        $script = <<<JS
    if (element) {
        element.dispatchEvent(new Event('$event'));
    }
    element != null
JS;

        $this->runScriptOnXpathElement($xpath, $script);
    }

    /**
     * Get the KeyboardEvent.key value for a given keycode.
     *
     * @param int $keycode
     *   The keycode for which to find the KeyboardEvent.key value.
     * @return string|null
     *   The corresponding KeyboardEvent.key value or NULL if not known.
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/API/UI_Events/Keyboard_event_key_values
     */
    protected function getKeycodeKeyValue(int $keycode): ?string
    {
        return match ($keycode) {
            8 => 'Backspace',
            9 => 'Tab',
            13 => 'Enter',
            16, 160, 161 => 'Shift',
            17, 162, 163 => 'Control',
            18, 164, 165 => 'Alt',
            19 => 'Pause',
            20 => 'CapsLock',
            27 => 'Escape',
            35 => 'End',
            36 => 'Home',
            37 => 'ArrowLeft',
            38 => 'ArrowUp',
            39 => 'ArrowRight',
            40 => 'ArrowDown',
            45 => 'Insert',
            46 => 'Delete',
            33 => 'PageUp',
            34 => 'PageDown',
            default => null,
        };
    }

    /**
     * Trigger a keyboard event on an element.
     *
     * @param string $xpath
     *   The xpath of the element on which to trigger the keyboard event.
     * @param string|int $char
     *   A single character (string) or keycode (integer) to associate with the keyboard event.
     * @param string|null $modifier
     *   An optional \Behat\Mink\KeyModifier::* modifier key (eg. KeyModifier::CTRL).
     * @param string $event
     *   The DevTools Protocol Input.dispatchKeyEvent.type string. One of "keyDown", "keyUp", "rawKeyDown", or "char".
     *
     * @throws \Behat\Mink\Exception\DriverException
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/API/KeyboardEvent/KeyboardEvent
     * @see \Behat\Mink\KeyModifier
     * @see https://chromedevtools.github.io/devtools-protocol/tot/Input/#method-dispatchKeyEvent
     */
    protected function triggerKeyboardEvent(
        string $xpath,
        $char,
        $modifier,
        string $event
    ): void {
        // Set up the devtools dispatchKeyEvent parameters, starting with type.
        $parameters = ['type' => $event];

        // Associate the character or keycode.
        $send_text = !in_array($event, ['keyUp', 'rawKeyDown']);
        switch (gettype($char)) {
            case 'string':
                if (mb_strlen($char) === 1) {
                    // A simple character. Send key and text (if necessary).
                    $parameters['key'] = $char;
                    $parameters['text'] = $send_text ? $char : '';
                } else {
                    throw new DriverException("Invalid character '{$char}'.");
                }
                break;

            case 'integer':
                // A keycode. Send nativeVirtualKeyCode, windowsVirtualKeyCode, key (if known), and text (if necessary).
                $parameters['nativeVirtualKeyCode'] = $char;
                $parameters['windowsVirtualKeyCode'] = $char;
                $parameters['key'] = $this->getKeycodeKeyValue($char) ?? '';
                $parameters['text'] = $send_text ? chr($char) : '';
                break;

            default:
                throw new DriverException("Unsupported char parameter type '" . gettype($char) . "'.");
        }

        // Set the modifier, if present.
        if (gettype($modifier) === 'string') {
            $modifiers = [
                KeyModifier::CTRL => 2,
                KeyModifier::ALT => 1,
                KeyModifier::SHIFT => 8,
                KeyModifier::META => 4,
            ];
            if (isset($modifiers[$modifier])) {
                $parameters['modifiers'] = $modifiers[$modifier];
            } else {
                throw new DriverException("Unsupported modifier key '{$modifier}'.");
            }
        }

        // Focus the element, if not already focused.
        $script = 'if (document.activeElement !== element) { element.focus(); }';
        $this->runScriptOnXpathElement($xpath, $script);

        // Dispatch the keyboard event.
        $this->page->send('Input.dispatchKeyEvent', $parameters);
    }

    /**
     * @param string $xpath
     * @param string $script
     * @param string|null $type
     * @throws \Behat\Mink\Exception\ElementNotFoundException
     * @throws \Exception
     */
    protected function runScriptOnXpathElement($xpath, $script, $type = null): mixed
    {
        $expression = $this->getXpathExpression($xpath);
        $expression .= <<<JS
    var element = xpath_result.iterateNext();
    if (null == element) {
        throw new Error("Element not found");
    }
JS;
        $expression .= $script;
        try {
            $result = $this->evaluateScriptInContext($expression, false);
        } catch (\Exception $exception) {
            if (str_contains($exception->getMessage(), 'Element not found')) {
                throw new ElementNotFoundException($this, $type, 'xpath', $xpath);
            }
            throw $exception;
        }
        return $result;
    }

    /**
     * @param  $xpath
     * @return array<int, float>
     */
    protected function getCoordinatesForXpath($xpath): array
    {
        $expression = $this->getXpathExpression($xpath);
        $expression .= <<<JS
    var element = xpath_result.iterateNext();
    var frame_x = 0, frame_y = 0, frame = element.ownerDocument.defaultView.frameElement;
    while (frame) {
        var frame_rect = frame.getBoundingClientRect();
        frame_x += frame_rect.left + frame.clientLeft;
        frame_y += frame_rect.top + frame.clientTop;
        frame = frame.ownerDocument.defaultView.frameElement;
    }
    rect = element.getBoundingClientRect();
    [rect.left + frame_x, rect.top + frame_y, rect.width, rect.height]
JS;

        [$left, $top, $width, $height] = $this->evaluateScriptInContext($expression, false);
        [$offset_left, $offset_top] = $this->getCrossOriginIframeOffset();
        return [ceil($left + $offset_left), ceil($top + $offset_top), floor($width), floor($height)];
    }

    /**
     * @param string $xpath
     * @return array
     * @throws \Behat\Mink\Exception\ElementNotFoundException
     */
    public function getEventListenersForXpath($xpath): array
    {
        $xpath = addslashes($xpath);
        $xpath = str_replace("\n", '\\n', $xpath);
        $script = <<<JS
        document.evaluate(
            "{$xpath}",
            {$this->getDocumentExpression()},
            null,
            XPathResult.FIRST_ORDERED_NODE_TYPE,
            null
        ).singleNodeValue;
JS;
        $result = $this->runScript($script)['result'];
        if ($result['type'] != 'object' || $result['subtype'] != 'node') {
            throw new ElementNotFoundException($this, null, 'xpath', $xpath);
        }

        // Get list of event listeners registered.
        $result = $this->page->send(
            'DOMDebugger.getEventListeners',
            [
                'objectId' => $result['objectId'],
            ]
        );

        return $result['listeners'];
    }

    /**
     * @param  $script
     */
    protected function runScript($script): array
    {
        $this->page->waitForLoad();
        return $this->page->send('Runtime.evaluate', ['expression' => $script], $this->iframe_session_id);
    }

    /**
     * The document expression to use inside generated script text.
     *
     * When $iframe_session_id is set, scripts execute directly inside the
     * iframe's own CDP session/context, and 'document' refers to the iframe
     * document.
     */
    protected function getDocumentExpression(): string
    {
        return $this->iframe_session_id !== null ? 'document' : $this->document;
    }

    /**
     * @param  $result
     * @return array
     */
    protected function fetchObjectProperties($result): array
    {
        $parameters = ['objectId' => $result['objectId'], 'ownProperties' => true];
        $properties = $this->page->send('Runtime.getProperties', $parameters, $this->iframe_session_id)['result'];
        $return = [];
        foreach ($properties as $property) {
            if ($property['name'] !== '__proto__' && $property['name'] !== 'length') {
                $value = $property['value'];
                if (
                    !empty($value['type']) && $value['type'] == 'object'
                    && !empty($value['className'])
                    && in_array($value['className'], ['Array', 'Object'])
                ) {
                    $return[$property['name']] = $this->fetchObjectProperties($value);
                } else {
                    if (
                        $value['type'] === 'number' && !array_key_exists('value', $value)
                        && array_key_exists('unserializableValue', $value) && $value['unserializableValue'] === '-0'
                    ) {
                        $return[$property['name']] = 0;
                    } elseif (
                        $value['type'] === 'function' && !array_key_exists('value', $value)
                        && array_key_exists('description', $value)
                    ) {
                        $return[$property['name']] = $value['description'];
                    } elseif (!array_key_exists('value', $value)) {
                        throw new DriverException('Property value not set');
                    } else {
                        $return[$property['name']] = $value['value'];
                    }
                }
            }
        }
        return $return;
    }

    /**
     * @param  $window_id
     * @throws \Behat\Mink\Exception\DriverException
     */
    protected function connectToWindow($window_id): void
    {
        if ($window_id === $this->current_window) {
            return;
        }
        $windows = json_decode($this->http_client->get($this->api_url . '/json/list'), true);

        foreach ($windows as $window) {
            if ($window['id'] == $window_id) {
                try {
                    $this->page?->close();
                } catch (ExceptionInterface | DriverException) {
                }
                $this->page = new ChromePage(
                    $window['webSocketDebuggerUrl'],
                    $this->options['socketTimeout'] ?? self::$socketTimeoutDefault
                );
                $this->page->connect();
                $this->current_window = $window_id;
                $this->document = 'document';
                return;
            }
        }

        throw new DriverException('No such window ' . $window_id);
    }

    protected function sendRequestHeaders(): void
    {
        $this->page->send('Network.setExtraHTTPHeaders', ['headers' => $this->request_headers ?: new \stdClass()]);
    }

    protected function waitForDom(): void
    {
        if (!$this->page->hasJavascriptDialog()) {
            $this->wait($this->domWaitTimeout, 'document.readyState == "complete"');
            $this->page->waitForLoad();
        }
    }

    /**
     * For more information see https://chromedevtools.github.io/devtools-protocol/tot/Page/#method-printToPDF
     *
     * @param string $filename
     * @param bool $landscape
     * @param bool $displayHeaderFooter
     * @param bool $printBackground
     * @param int $scale
     * @param float $paperWidth
     * @param float $paperHeight
     * @param float $marginTop
     * @param float $marginBottom
     * @param float $marginLeft
     * @param float $marginRight
     * @param string $pageRanges
     * @param bool $ignoreInvalidPageRanges
     * @param string $headerTemplate
     * @param string $footerTemplate
     * @throws \Exception
     */
    public function printToPDF(
        $filename,
        $landscape = false,
        $displayHeaderFooter = false,
        $printBackground = false,
        $scale = 1,
        $paperWidth = 8.5,
        $paperHeight = 11.0,
        $marginTop = 1.0,
        $marginBottom = 1.0,
        $marginLeft = 1.0,
        $marginRight = 1.0,
        $pageRanges = '',
        $ignoreInvalidPageRanges = false,
        $headerTemplate = '',
        $footerTemplate = ''
    ): void {
        if (false === $this->browser->isHeadless()) {
            throw new \RuntimeException('Page.printToPDF is only available in headless mode.');
        }

        $options = [
            'landscape' => $landscape,
            'displayHeaderFooter' => $displayHeaderFooter,
            'printBackground' => $printBackground,
            'scale' => $scale,
            'paperWidth' => $paperWidth,
            'paperHeight' => $paperHeight,
            'marginTop' => $marginTop,
            'marginBottom' => $marginBottom,
            'marginLeft' => $marginLeft,
            'marginRight' => $marginRight,
            'pageRanges' => $pageRanges,
            'ignoreInvalidPageRanges' => $ignoreInvalidPageRanges,
            'headerTemplate' => $headerTemplate,
            'footerTemplate' => $footerTemplate
        ];

        $response = $this->page->send('Page.printToPDF', $options);

        if (false === array_key_exists('data', $response) || false === $pdfData = base64_decode($response['data'])) {
            throw new \Exception('PDF could not be created.');
        }

        file_put_contents($filename, $pdfData);
    }

    /**
     * For more information see https://chromedevtools.github.io/devtools-protocol/tot/Page/#method-captureScreenshot
     *
     * @param string $filename
     * @param array $options
     * @throws \Exception
     */
    public function captureScreenshot($filename, $options = []): void
    {
        $response = $this->page->send('Page.captureScreenshot', $options);

        if (false === array_key_exists('data', $response) || false === $imageData = base64_decode($response['data'])) {
            throw new \Exception('Screenshot could not be created.');
        }

        file_put_contents($filename, $imageData);
    }
}
