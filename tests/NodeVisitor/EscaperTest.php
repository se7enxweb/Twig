<?php

namespace Twig\Tests\NodeVisitor;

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
use Twig\Node\EmptyNode;
use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

class EscaperTest extends TestCase
{
    public function testAutoescapeTagAroundAnEmbedTag()
    {
        $env = new Environment(new ArrayLoader([
            'index' => '{% autoescape "css" %}{% embed "embedded" %}{% block content %}{{ foo }}{% endblock %}{% endembed %}{% endautoescape %}',
            'embedded' => '{% block content %}{% endblock %}',
        ]));

        $this->assertSame('\3C br\3E ', $env->render('index', ['foo' => '<br>']));
    }

    public function testTemplatesEmbeddedByAnotherTagUseTheStrategyOfTheEnclosingAutoescapeTag()
    {
        $env = new Environment(new ArrayLoader([
            'index' => "{% autoescape 'css' %}{% embedded %}{{ foo }}{% endembedded %}{% endautoescape %}",
        ]));
        $env->addTokenParser(new class extends AbstractTokenParser {
            public function parse(Token $token): Node
            {
                $stream = $this->parser->getStream();
                $stream->expect(Token::BLOCK_END_TYPE);
                $module = $this->parser->parse($stream, static function (Token $token) { return $token->test('endembedded'); }, true);
                $this->parser->embedTemplate($module);
                $stream->expect(Token::BLOCK_END_TYPE);

                return new EmbedNode($module->getTemplateName(), $module->getAttribute('index'), null, false, false, $token->getLine());
            }

            public function getTag(): string
            {
                return 'embedded';
            }
        });

        $this->assertSame('\3C br\3E ', $env->render('index', ['foo' => '<br>']));
    }

    public function testTemplatesCompiledWhileParsingAnAutoescapeTagKeepTheirOwnStrategy()
    {
        $env = new Environment(new ArrayLoader([
            'index' => '{% autoescape false %}{% load_other %}{% endautoescape %}',
            'other' => '{{ foo }}',
        ]));
        $env->addTokenParser(new class extends AbstractTokenParser {
            public function parse(Token $token): Node
            {
                $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);
                $this->parser->getEnvironment()->load('other');

                return new EmptyNode($token->getLine());
            }

            public function getTag(): string
            {
                return 'load_other';
            }
        });

        $env->load('index');

        $this->assertSame('&lt;br&gt;', $env->render('other', ['foo' => '<br>']));
    }

    public function testSyntaxErrorInsideAnEmbedTagDoesNotAffectTheNextTemplate()
    {
        $env = new Environment(new ArrayLoader([
            'broken' => "{% autoescape false %}{% embed 'layout' %}{% block content %}{{ foo( }}{% endblock %}{% endembed %}{% endautoescape %}",
            'layout' => '{% block content %}{% endblock %}',
            'index' => "{% embed 'layout' %}{% block content %}{{ foo }}{% endblock %}{% endembed %}",
        ]));

        try {
            $env->load('broken');
            $this->fail('Compiling the template should fail.');
        } catch (SyntaxError $e) {
        }

        $this->assertSame('&lt;br&gt;', $env->render('index', ['foo' => '<br>']));
    }
}
