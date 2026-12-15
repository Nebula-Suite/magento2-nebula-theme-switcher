<?php

declare(strict_types=1);

namespace Nebula\ThemeSwitcher\Test\Unit\Plugin;

use Magento\Backend\Block\Widget;
use Magento\Backend\Block\Widget\Form\Container as LegacyFormContainer;
use Magento\Backend\Model\View\Result\Page;
use Magento\Catalog\Controller\Adminhtml\Product\Attribute\Edit;
use Magento\Catalog\Model\ResourceModel\Eav\AttributeFactory;
use Magento\Customer\Controller\Adminhtml\Group\NewAction;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Layout;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Result\PageFactory;
use Nebula\Component\Api\V1\DefinitionResolverInterface;
use Nebula\Form\Model\Form\RouteFormMap;
use Nebula\ThemeSwitcher\Helper\Config;
use Nebula\ThemeSwitcher\Plugin\BridgeFixAttributeEditController;
use Nebula\ThemeSwitcher\Plugin\BridgeRemoveCustomerGroupEditBlock;
use Nebula\ThemeSwitcher\Plugin\BridgeSuppressLegacyForm;
use Nebula\ThemeSwitcher\Plugin\BridgeSuppressReplacedBlock;
use Nebula\ThemeSwitcher\Plugin\BridgeSuppressReplacedBlockClass;
use PHPUnit\Framework\TestCase;

/**
 * The rest of a form definition's takeover stands down with the injection when a legacy admin theme is chosen.
 *
 * Only `InjectFormLayout` was bridged, so under Magento's backend theme a page lost its core form to the
 * suppressors and got no Nebula form in its place: the attribute edit page showed only its buttons,
 * and so did 15 other routes with `replaces`. Each bridge is checked both ways:
 * core's page runs in legacy mode, and Nebula's takeover is untouched in Nebula mode.
 */
class LegacyFormTakeoverBridgesTest extends TestCase
{
    private function config(bool $nebulaActive): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isNebulaActive')->willReturn($nebulaActive);

        return $config;
    }

    /** A route map that claims every route, replacing the block named `group_form`. */
    private function routeFormMap(): RouteFormMap
    {
        $map = $this->createStub(RouteFormMap::class);
        $map->method('find')->willReturn([
            'form_id' => 'probe_edit',
            'replaces' => ['group_form'],
            'replaces_class' => [Widget::class],
        ]);

        return $map;
    }

    private function request(): RequestInterface
    {
        $request = $this->createStub(\Magento\Framework\App\Request\Http::class);
        $request->method('getFullActionName')->willReturn('probe_edit');

        return $request;
    }

    public function testAReplacedBlockRendersInLegacyModeAndIsBlankedInNebulaMode(): void
    {
        $block = $this->createStub(Widget::class);
        $block->method('getNameInLayout')->willReturn('group_form');
        $proceed = static fn (): string => '<form>core</form>';

        $legacy = new BridgeSuppressReplacedBlock($this->request(), $this->routeFormMap(), $this->config(false));
        $nebula = new BridgeSuppressReplacedBlock($this->request(), $this->routeFormMap(), $this->config(true));

        self::assertSame('<form>core</form>', $legacy->aroundToHtml($block, $proceed));
        self::assertSame('', $nebula->aroundToHtml($block, $proceed));
    }

    public function testALegacyFormContainerRendersInLegacyModeAndIsBlankedInNebulaMode(): void
    {
        $container = $this->createStub(LegacyFormContainer::class);
        $proceed = static fn (): string => '<form>core</form>';

        $legacy = new BridgeSuppressLegacyForm($this->request(), $this->routeFormMap(), $this->config(false));
        $nebula = new BridgeSuppressLegacyForm($this->request(), $this->routeFormMap(), $this->config(true));

        self::assertSame('<form>core</form>', $legacy->aroundToHtml($container, $proceed));
        self::assertNotSame('<form>core</form>', $nebula->aroundToHtml($container, $proceed));
    }

    public function testAReplacedClassIsBuiltAsItselfInLegacyMode(): void
    {
        $built = [];
        $proceed = static function ($type, $name = '', array $arguments = []) use (&$built) {
            $built[] = $type;
            return null;
        };
        $layout = $this->createStub(Layout::class);

        (new BridgeSuppressReplacedBlockClass(
            $this->request(),
            $this->routeFormMap(),
            $this->createStub(DefinitionResolverInterface::class),
            $this->config(false)
        ))->aroundCreateBlock($layout, $proceed, Widget::class, 'group_form');
        (new BridgeSuppressReplacedBlockClass(
            $this->request(),
            $this->routeFormMap(),
            $this->createStub(DefinitionResolverInterface::class),
            $this->config(true)
        ))->aroundCreateBlock($layout, $proceed, Widget::class, 'group_form');

        self::assertSame([Widget::class, \Magento\Framework\View\Element\Text::class], $built);
    }

    /** The original replaces core's attribute Edit controller and never calls it. */
    public function testCoreAttributeEditControllerRunsInLegacyMode(): void
    {
        $bridge = new BridgeFixAttributeEditController(
            $this->createStub(AttributeFactory::class),
            $this->createStub(EavConfig::class),
            $this->createStub(Registry::class),
            $this->createStub(ManagerInterface::class),
            $this->createStub(RedirectFactory::class),
            $this->createStub(PageFactory::class),
            $this->config(false)
        );
        $coreResult = $this->createStub(Page::class);

        self::assertSame($coreResult, $bridge->aroundExecute($this->createStub(Edit::class), static fn () => $coreResult));
    }

    public function testCoreCustomerGroupBlockStaysInLegacyModeAndGoesInNebulaMode(): void
    {
        $action = $this->createStub(NewAction::class);

        $kept = $this->createMock(LayoutInterface::class);
        $kept->expects(self::never())->method('unsetElement');
        $legacyPage = $this->createStub(Page::class);
        $legacyPage->method('getLayout')->willReturn($kept);
        (new BridgeRemoveCustomerGroupEditBlock($this->config(false)))->afterExecute($action, $legacyPage);

        $removed = $this->createMock(LayoutInterface::class);
        $removed->expects(self::once())->method('unsetElement')->with('group');
        $nebulaPage = $this->createStub(Page::class);
        $nebulaPage->method('getLayout')->willReturn($removed);
        (new BridgeRemoveCustomerGroupEditBlock($this->config(true)))->afterExecute($action, $nebulaPage);
    }

    /**
     * Every Nebula_Form admin plugin takes a page over from core, so each one needs a bridge. A plugin added
     * without one blanks its core page again under a legacy theme, which is how #436 happened.
     */
    public function testEveryFormTakeoverPluginIsBridged(): void
    {
        $code = dirname(__DIR__, 4);
        $plugins = simplexml_load_file($code . '/module-nebula-form/etc/adminhtml/di.xml');
        $bridges = simplexml_load_file($code . '/magento2-nebula-theme-switcher/etc/adminhtml/di.xml');
        self::assertNotFalse($plugins);
        self::assertNotFalse($bridges);

        $declared = array_map('strval', $plugins->xpath('//plugin/@type') ?: []);
        $bridged = array_map('strval', $bridges->xpath('//preference/@for') ?: []);

        self::assertNotEmpty($declared);
        self::assertSame([], array_values(array_diff($declared, $bridged)), 'Nebula_Form plugins with no legacy-mode bridge');
    }

    /**
     * A Nebula controller that replaces a core admin controller by preference runs under a legacy admin theme too,
     * where its Nebula page draws empty or unstyled; ThemeSwitcher has to bridge it back to core's action.
     */
    public function testEveryCoreControllerPreferenceIsBridged(): void
    {
        $code = dirname(__DIR__, 4);
        $bridges = simplexml_load_file($code . '/magento2-nebula-theme-switcher/etc/adminhtml/di.xml');
        self::assertNotFalse($bridges);
        $bridged = array_map('strval', $bridges->xpath('//preference/@for') ?: []);

        $replacing = [];
        foreach (array_merge(glob($code . '/*/etc/di.xml') ?: [], glob($code . '/*/etc/adminhtml/di.xml') ?: []) as $file) {
            if (str_contains($file, '/magento2-nebula-theme-switcher/')) {
                continue;
            }
            $xml = simplexml_load_file($file);
            self::assertNotFalse($xml, $file);
            foreach ($xml->xpath('//preference') ?: [] as $preference) {
                if (preg_match('/^Magento\\\\[^\\\\]+\\\\Controller\\\\Adminhtml\\\\/', (string) $preference['for']) === 1) {
                    $replacing[] = (string) $preference['type'];
                }
            }
        }

        self::assertNotEmpty($replacing);
        self::assertSame([], array_values(array_diff($replacing, $bridged)), 'Core controller replacements with no legacy-mode bridge');
    }
}
