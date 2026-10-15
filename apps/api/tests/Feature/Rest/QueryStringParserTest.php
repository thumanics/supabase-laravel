<?php

namespace Tests\Feature\Rest;

use PHPUnit\Framework\TestCase;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\LogicGroup;
use SupabaseLaravel\Rest\Query\QueryStringParser;

/**
 * The PostgREST grammar, without HTTP nor database.
 */
class QueryStringParserTest extends TestCase
{
    private QueryStringParser $parser;

    protected function setUp(): void
    {
        $this->parser = new QueryStringParser;
    }

    public function test_it_keeps_repeated_keys_and_url_decodes(): void
    {
        $query = $this->parser->parse('age=gte.18&age=lte.65&name=eq.Jean%20Dupont&city=like.Ab%2A');

        $conditions = $query->filters->children;
        $this->assertCount(4, $conditions);
        $this->assertSame(['gte', '18'], [$conditions[0]->operator, $conditions[0]->value]);
        $this->assertSame(['lte', '65'], [$conditions[1]->operator, $conditions[1]->value]);
        $this->assertSame('Jean Dupont', $conditions[2]->value);
        $this->assertSame('Ab*', $conditions[3]->value);
    }

    public function test_select_with_aliases_and_nested_embeds(): void
    {
        $query = $this->parser->parse('select='.rawurlencode('id, who:first_name, roles(name, perms:permissions(*))'));

        $this->assertSame(['id', 'first_name', 'roles'], array_map(fn ($field) => $field->name, $query->select));
        $this->assertSame('who', $query->select[1]->alias);
        $this->assertSame('perms', $query->select[2]->children[1]->alias);
        $this->assertTrue($query->select[2]->children[1]->children[0]->isStar());
        $this->assertSame(['roles', 'roles.permissions'], $query->embeddedPaths());
    }

    public function test_in_lists_and_is_values(): void
    {
        $query = $this->parser->parse('id=in.(1,"a,b",null)&deleted_at=is.null&active=not.is.true');

        [$in, $isNull, $notTrue] = $query->filters->children;
        $this->assertSame(['1', 'a,b', null], $in->value);
        $this->assertNull($isNull->value);
        $this->assertTrue($notTrue->value);
        $this->assertTrue($notTrue->negated);
    }

    public function test_logic_trees_and_de_morgan(): void
    {
        $query = $this->parser->parse('not.or=(a.eq.1,and(b.gt.2,c.like."x,y"))');

        $normalized = $query->filters->normalized()->children[0];
        $this->assertInstanceOf(LogicGroup::class, $normalized);
        $this->assertSame('and', $normalized->type);

        [$a, $inner] = $normalized->children;
        $this->assertInstanceOf(Condition::class, $a);
        $this->assertTrue($a->negated);
        $this->assertSame('or', $inner->type);
        $this->assertSame('x,y', $inner->children[1]->value);
        $this->assertTrue($inner->children[1]->negated);
    }

    public function test_order_terms(): void
    {
        $order = $this->parser->parse('order=name.desc.nullslast,id')->order;

        $this->assertSame(['name', 'desc', 'last'], [$order[0]->column, $order[0]->direction, $order[0]->nulls]);
        $this->assertSame(['id', 'asc', null], [$order[1]->column, $order[1]->direction, $order[1]->nulls]);
    }

    public function test_malformed_input_is_a_parse_error(): void
    {
        foreach (['name=Alpha', 'or=(a.eq.1', 'order=name.sideways', 'select=a(b', 'id=in.1,2'] as $queryString) {
            try {
                $this->parser->parse($queryString);
                $this->fail("{$queryString} should not parse");
            } catch (RestException $exception) {
                $this->assertSame('PGRST100', $exception->errorCode, $queryString);
            }
        }
    }
}
