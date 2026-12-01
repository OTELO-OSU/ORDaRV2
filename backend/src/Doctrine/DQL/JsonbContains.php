<?php
namespace App\Doctrine\DQL;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

class JsonbContains extends FunctionNode
{
    private Node $leftExpr;
    private Node $rightExpr;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->leftExpr = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->rightExpr = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf(
            '%s::jsonb @> %s::jsonb',
            $this->leftExpr->dispatch($sqlWalker),
            $this->rightExpr->dispatch($sqlWalker)
        );
    }
}