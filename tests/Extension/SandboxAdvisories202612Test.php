<?php

namespace Twig\Tests\Extension;

/*
 * This file is part of Twig.
 *
 * (c) Fabien Potencier
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityNotAllowedFilterError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFunction;

/**
 * Regression tests of the sandbox fixes backported from Twig 3.32.1
 * (CVE-2026-156287, CVE-2026-156288). The autoescape fixes of the same release
 * (CVE-2026-156285, CVE-2026-156286) are covered by the embed*, macro* and
 * block_in_macro fixtures in tests/Fixtures/tags/autoescape and by
 * EscaperAdvisories202612Test.
 */
class SandboxAdvisories202612Test extends TestCase
{
    private function env($sandboxed, array $templates, array $tags = [], array $filters = [], array $methods = [], array $functions = [])
    {
        $twig = new Environment(new ArrayLoader($templates), ['debug' => true, 'cache' => false, 'autoescape' => false]);
        $twig->addExtension(new SandboxExtension(new SecurityPolicy($tags, $filters, $methods, [], $functions), $sandboxed));

        return $twig;
    }

    /**
     * CVE-2026-156288: the result of an operator can hold its operands, like the arrays of an array union.
     *
     * @dataProvider getToStringThroughArrayUnionTemplates
     */
    public function testToStringThroughArrayUnionIsChecked($template)
    {
        $twig = $this->env(true, ['index' => $template, 'layout' => '{% block content %}{% endblock %}'], ['if', 'for', 'include', 'extends', 'import', 'from', 'embed'], ['join', 'replace', 'sort'], [], ['include', 'block', 'max', 'min']);
        Advisories202612Stringable::$called = 0;

        try {
            $twig->load('index')->render(['obj' => new Advisories202612Stringable(), 'some_array' => [new Advisories202612Stringable()]]);
            $this->fail('The sandbox must check __toString() on an object inside an array union');
        } catch (SecurityNotAllowedMethodError $e) {
            $this->assertSame(Advisories202612Stringable::class, $e->getClassName());
            $this->assertSame('__tostring', $e->getMethodName());
        }
        $this->assertSame(0, Advisories202612Stringable::$called);
    }

    public function getToStringThroughArrayUnionTemplates()
    {
        return [
            'join_var' => ['{{ (some_array + [])|join(", ") }}'],
            'join_right' => ['{{ ([] + [obj])|join }}'],
            'join_mapping' => ['{{ ({k: obj} + {})|join }}'],
            'join_chained' => ['{{ ([] + [] + [obj])|join }}'],
            'replace' => ['{{ "0"|replace([obj] + []) }}'],
            'replace_mapping' => ['{{ "x"|replace({x: obj} + {}) }}'],
            'in' => ['{% if "foo" in ([obj] + []) %}LEAK{% endif %}'],
            'not_in' => ['{% if "foo" not in ([obj] + []) %}{% else %}LEAK{% endif %}'],
            'in_left' => ['{% if ([obj] + []) in [["foo"]] %}LEAK{% endif %}'],
            'equal' => ['{% if ([obj] + []) == ["foo"] %}LEAK{% endif %}'],
            'not_equal' => ['{% if ([obj] + []) != ["foo"] %}{% else %}LEAK{% endif %}'],
            'less' => ['{% if ([obj] + []) < ["g"] %}LEAK{% endif %}'],
            'greater' => ['{% if ([obj] + []) > ["a"] %}LEAK{% endif %}'],
            'less_equal' => ['{% if ([obj] + []) <= ["g"] %}LEAK{% endif %}'],
            'greater_equal' => ['{% if ([obj] + []) >= ["a"] %}LEAK{% endif %}'],
            'spaceship' => ['{{ ([obj] + []) <=> ["foo"] }}'],
            'nested' => ['{% if ([[obj]] + []) == [["foo"]] %}LEAK{% endif %}'],
            'in_array_literal' => ['{% if [[obj] + []] == [["foo"]] %}LEAK{% endif %}'],
            'ternary_operand' => ['{{ (true ? [obj] + [] : [])|join }}'],
            'nullcoalesce_operand' => ['{{ (null ?? ([obj] + []))|join }}'],
            'elvis_operand' => ['{{ (([obj] + []) ?: [])|join }}'],
            'sort_input' => ['{% for x in ([obj, "a"] + [])|sort %}{% endfor %}'],
            'max_argument' => ['{{ max([obj] + {1: "a"}) is same as("a") ? "1" : "0" }}'],
            'min_argument' => ['{{ min([obj] + {1: "a"}) is same as("a") ? "1" : "0" }}'],
            'include_function' => ['{{ include([obj] + []) }}'],
            'include_tag' => ['{% include [obj] + [] %}'],
            'extends' => ['{% extends [obj] + [] %}'],
            'import' => ['{% import [obj] + [] as m %}'],
            'from' => ['{% from [obj] + [] import m %}'],
            'embed' => ['{% embed [obj] + [] %}{% endembed %}'],
            'block_function' => ['{{ block("content", [obj] + []) }}'],
        ];
    }

    public function testArrayUnionAndArithmeticStillWork()
    {
        $twig = $this->env(true, [
            'index' => '{{ ([1, 2] + [3, 4, 5])|join(",") }}|{{ 1 + 2 }}|{{ -(1 - 3) }}|{{ ([obj] + [])|join }}|{{ "foo" in ([obj] + []) ? "in" : "out" }}|{{ include(["missing"] + {1: "layout"}) }}',
            'layout' => 'layout',
        ], [], ['join'], [Advisories202612Stringable::class => '__toString'], ['include']);

        $this->assertSame('1,2,5|3|2|foo|in|layout', $twig->load('index')->render(['obj' => new Advisories202612Stringable()]));
    }

    /**
     * CVE-2026-156288: arithmetic on an object that overloads operators (BcMath\Number) returns an object.
     *
     * @dataProvider getToStringThroughArithmeticTemplates
     */
    public function testToStringThroughArithmeticIsChecked($template)
    {
        if (!class_exists(\BcMath\Number::class)) {
            $this->markTestSkipped('This test requires BcMath\Number (PHP 8.4 and later with bcmath).');
        }

        $twig = $this->env(true, ['index' => $template], [], ['join']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $this->expectExceptionMessage('Calling "__tostring" method on a "BcMath\Number" object is not allowed');
        $twig->load('index')->render(['num' => new \BcMath\Number('42')]);
    }

    public function getToStringThroughArithmeticTemplates()
    {
        return [
            'add' => ['{{ num + 0 }}'],
            'sub' => ['{{ num - 0 }}'],
            'mul' => ['{{ num * 1 }}'],
            'div' => ['{{ num / 1 }}'],
            'mod' => ['{{ num % 100 }}'],
            'power' => ['{{ num ** 1 }}'],
            'neg' => ['{{ -num }}'],
            'pos' => ['{{ +num }}'],
            'in_array_literal' => ['{{ [num + 0]|join }}'],
            'comparison' => ['{{ (num + 0) == "42" ? "1" : "0" }}'],
        ];
    }

    /**
     * CVE-2026-156287: a render that leaves its sandboxed section must not disable the sandbox
     * of another render that runs interleaved (in a fiber) and is still inside its own section.
     */
    public function testSandboxTagStaysEnabledWhenAnInterleavedRenderLeavesItsSandbox()
    {
        if (\PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('Interleaved renders need fibers (PHP 8.1 and later).');
        }

        $twig = $this->env(false, [
            'page' => '{{ suspend() }}{% sandbox %}{% include tpl %}{% endsandbox %}',
            'a' => '{{ suspend() }}',
            'b' => '{{ suspend() }}{% include "c" %}',
            'c' => '{{ "c"|upper }}',
        ], ['include'], [], [], ['suspend']);
        $twig->addFunction(new TwigFunction('suspend', function () { \Fiber::suspend(); }));

        $this->assertInterleavedRendersKeepTheSandbox($twig);
    }

    /**
     * CVE-2026-156287, for the "sandboxed" argument of the include() function.
     */
    public function testSandboxedIncludeFunctionStaysEnabledWhenAnInterleavedRenderLeavesItsSandbox()
    {
        if (\PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('Interleaved renders need fibers (PHP 8.1 and later).');
        }

        $twig = $this->env(false, [
            'page' => '{{ suspend() }}{{ include(tpl, sandboxed = true) }}',
            'a' => '{{ suspend() }}',
            'b' => '{{ suspend() }}{{ include("c") }}',
            'c' => '{{ "c"|upper }}',
        ], [], [], [], ['include', 'suspend']);
        $twig->addFunction(new TwigFunction('suspend', function () { \Fiber::suspend(); }));

        $this->assertInterleavedRendersKeepTheSandbox($twig);
    }

    private function assertInterleavedRendersKeepTheSandbox(Environment $twig)
    {
        // Twig 2 renders into output buffers, which fibers share: the buffers the
        // interleaved renders leave open are closed again below
        $level = ob_get_level();
        try {
            $a = new \Fiber(function () use ($twig) { return $twig->render('page', ['tpl' => 'a']); });
            $b = new \Fiber(function () use ($twig) { return $twig->render('page', ['tpl' => 'b']); });
            $a->start();
            $b->start();
            // both renders enter their sandboxed section
            $a->resume();
            $b->resume();
            // a leaves its section and finishes
            $a->resume();
            $this->assertTrue($a->isTerminated());

            // b is still inside its section: the upper filter is not allowed there
            try {
                $b->resume();
                $this->fail('The sandbox must stay enabled while another render is inside its sandboxed section');
            } catch (SecurityNotAllowedFilterError $e) {
                $this->assertSame('upper', $e->getFilterName());
            }
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}

class Advisories202612Stringable
{
    public static $called = 0;

    public function __toString()
    {
        ++self::$called;

        return 'foo';
    }
}
