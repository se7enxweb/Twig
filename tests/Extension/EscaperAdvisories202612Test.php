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
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\Node\EmbedNode;
use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/**
 * The tests Twig 3.32.1 added to EscaperTest for CVE-2026-156285, written for Twig 2.
 */
class EscaperAdvisories202612Test extends TestCase
{
    public function testAutoescapeAppliesToTheBlocksOfAnEmbed()
    {
        $twig = new Environment(new ArrayLoader([
            'index' => '{% autoescape "html" %}{% embed "embedded" %}{% block content %}{{ foo }}{% endblock %}{% endembed %}{% endautoescape %}',
            'embedded' => '{% block content %}{% endblock %}',
        ]), ['autoescape' => false]);

        $this->assertSame('&lt;br&gt;', $twig->render('index', ['foo' => '<br>']));
    }

    public function testAutoescapeAppliesToATemplateEmbeddedByAnotherTag()
    {
        $twig = new Environment(new ArrayLoader(['index' => "{% autoescape 'css' %}{% embedded %}{{ foo }}{% endembedded %}{% endautoescape %}"]));
        $twig->addTokenParser(new EscaperAdvisories202612EmbeddedTokenParser());

        $this->assertSame('\3C br\3E ', $twig->render('index', ['foo' => '<br>']));
    }

    public function testAutoescapeDoesNotApplyToATemplateCompiledWhileParsing()
    {
        $twig = new Environment(new ArrayLoader([
            'index' => '{% autoescape false %}{% load_other %}{% endautoescape %}',
            'other' => '{{ foo }}',
        ]));
        $twig->addTokenParser(new EscaperAdvisories202612LoadOtherTokenParser($twig));
        $twig->load('index');

        $this->assertSame('&lt;br&gt;', $twig->render('other', ['foo' => '<br>']));
    }

    public function testAutoescapeIsResetAfterASyntaxErrorInsideAnEmbed()
    {
        $twig = new Environment(new ArrayLoader([
            'broken' => "{% autoescape false %}{% embed 'layout' %}{% block content %}{{ foo( }}{% endblock %}{% endembed %}{% endautoescape %}",
            'layout' => '{% block content %}{% endblock %}',
            'index' => "{% embed 'layout' %}{% block content %}{{ foo }}{% endblock %}{% endembed %}",
        ]));

        try {
            $twig->load('broken');
            $this->fail('Compiling the template should fail.');
        } catch (SyntaxError $e) {
        }

        $this->assertSame('&lt;br&gt;', $twig->render('index', ['foo' => '<br>']));
    }
}

class EscaperAdvisories202612EmbeddedTokenParser extends AbstractTokenParser
{
    public function parse(Token $token)
    {
        $stream = $this->parser->getStream();
        $stream->expect(Token::BLOCK_END_TYPE);
        $module = $this->parser->parse($stream, function (Token $token) { return $token->test('endembedded'); }, true);
        $this->parser->embedTemplate($module);
        $stream->expect(Token::BLOCK_END_TYPE);

        return new EmbedNode($module->getTemplateName(), $module->getAttribute('index'), null, false, false, $token->getLine());
    }

    public function getTag()
    {
        return 'embedded';
    }
}

class EscaperAdvisories202612LoadOtherTokenParser extends AbstractTokenParser
{
    private $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function parse(Token $token)
    {
        $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);
        $this->twig->load('other');

        return new Node([], [], $token->getLine());
    }

    public function getTag()
    {
        return 'load_other';
    }
}
