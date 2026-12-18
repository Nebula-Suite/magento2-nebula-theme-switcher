<?php

declare(strict_types=1);

namespace Nebula\ThemeSwitcher\Test\Unit\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Core\Block\Menu;
use Nebula\ThemeSwitcher\Helper\Config;
use Nebula\ThemeSwitcher\Plugin\AppendLegacyMenuSwitcher;

/**
 * The oracle is "is the switcher in the returned HTML", asserted before "is it in the right
 * place", because those are two different severities. A switcher rendered in an odd spot is
 * cosmetic. A switcher missing from a legacy admin theme removes the only control that leads back
 * to Nebula, which is how this module was found broken: Mirasvit_Core appends a <script> to the
 * same menu block at sortOrder 0, the end-anchored patterns this plugin used then matched nothing,
 * and preg_replace answered with the unchanged subject — a string, so the is_string() fallback
 * guarding the miss never ran and the switcher was dropped in silence.
 */
class AppendLegacyMenuSwitcherTest extends TestCase
{
    private const SWITCHER = '<li class="item-theme-switcher">switcher</li>';

    /** What another module appends to the menu block after this plugin's anchors. */
    private const FOREIGN_TAIL = "\n<script>console.log('not ours');</script>\n";

    private const LEGACY_MENU = '<nav class="legacy-menu"><ul class="menu"><li>Sales'
        . '<div><ul><li>Orders</li></ul></div></li></ul></nav>';

    private const NEBULA_VERSION_LINE = '<div class="px-3 pt-2 pb-1 nebula-menu-text">'
        . '<p>Nebula v1.3.0</p></div>';

    private const NEBULA_MENU = '<div class="nebula-sidebar"><ul><li>Sales</li></ul>'
        . '<div class="nebula-sidebar-footer px-3"><a>Help</a>'
        . self::NEBULA_VERSION_LINE
        . '</div></div>';

    public function testKeepsTheSwitcherWhenAnotherModuleHasAppendedToTheLegacyMenu(): void
    {
        $html = $this->plugin(nebulaActive: false)->afterToHtml(
            $this->menu(),
            self::LEGACY_MENU . self::FOREIGN_TAIL
        );

        $this->assertStringContainsString(self::SWITCHER, $html, 'This is the regression.');
        $this->assertStringContainsString(
            self::SWITCHER . '</ul></nav>',
            $html,
            'It belongs as the last item of the top-level menu list, not after the foreign markup.'
        );
        $this->assertStringEndsWith(
            self::FOREIGN_TAIL,
            $html,
            'What another plugin appended stays appended.'
        );
    }

    public function testKeepsTheSwitcherWhenAnotherModuleHasAppendedToTheNebulaMenu(): void
    {
        $html = $this->plugin(nebulaActive: true)->afterToHtml(
            $this->menu(),
            self::NEBULA_MENU . self::FOREIGN_TAIL
        );

        $this->assertStringContainsString(
            self::SWITCHER . self::NEBULA_VERSION_LINE,
            $html,
            'The switcher sits above the version line, inside the sidebar footer.'
        );
    }

    /**
     * The version line is decoration and a redesign may drop it. The footer it lives in is the
     * structure the switcher belongs to, so that is the second anchor.
     */
    public function testFallsBackToTheFooterWhenTheNebulaVersionLineIsGone(): void
    {
        $menuWithoutVersionLine = str_replace(self::NEBULA_VERSION_LINE, '', self::NEBULA_MENU);

        $html = $this->plugin(nebulaActive: true)->afterToHtml(
            $this->menu(),
            $menuWithoutVersionLine
        );

        $this->assertStringContainsString(
            '<div class="nebula-sidebar-footer px-3">' . self::SWITCHER,
            $html,
            'First in the footer is a placement. Nowhere is not.'
        );
    }

    /**
     * @param string $menuHtml markup that carries none of the anchors this plugin knows
     */
    #[DataProvider('unrecognisedMenuProvider')]
    public function testStillEmitsTheSwitcherWhenNoAnchorIsFound(
        bool $nebulaActive,
        string $menuHtml
    ): void {
        $html = $this->plugin($nebulaActive)->afterToHtml($this->menu(), $menuHtml);

        $this->assertStringContainsString(
            self::SWITCHER,
            $html,
            'An unplaceable switcher is appended, never dropped: it is the way back to Nebula.'
        );
    }

    /**
     * @return array<string, array{0: bool, 1: string}>
     */
    public static function unrecognisedMenuProvider(): array
    {
        return [
            'legacy markup with no nav' => [false, '<ul class="menu"><li>Sales</li></ul>'],
            'legacy markup with no list' => [false, '<nav class="legacy-menu">Sales</nav>'],
            'nebula markup with no footer' => [true, '<div class="nebula-sidebar">Sales</div>'],
        ];
    }

    /**
     * The block is disabled, or has no second theme to offer, and renders nothing. Whitespace
     * counts as nothing: a template that returns early still ends with a newline, and appending
     * that would move the foreign markup for no reason.
     */
    public function testLeavesTheMenuAloneWhenTheSwitcherRendersNothing(): void
    {
        $html = $this->plugin(nebulaActive: false)
            ->afterToHtml($this->menu("\n  \n"), self::LEGACY_MENU);

        $this->assertSame(self::LEGACY_MENU, $html);
    }

    private function plugin(bool $nebulaActive): AppendLegacyMenuSwitcher
    {
        $config = $this->createStub(Config::class);
        $config->method('isNebulaActive')->willReturn($nebulaActive);

        return new AppendLegacyMenuSwitcher($config);
    }

    private function menu(string $childHtml = self::SWITCHER): Menu
    {
        $menu = $this->createStub(Menu::class);
        $menu->method('getChildHtml')->willReturn($childHtml);

        return $menu;
    }
}
