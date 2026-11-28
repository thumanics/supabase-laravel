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

    public function test_array_range_and_full_text_operators(): void
    {
        $query = $this->parser->parse('tags=cs.{a,b}&period=not.ov.[1,5)&body=fts(english).fat%20cat&title=wfts.cat&name=imatch.^a');

        [$cs, $ov, $fts, $wfts, $imatch] = $query->filters->children;
        $this->assertSame(['cs', '{a,b}', false], [$cs->operator, $cs->value, $cs->negated]);
        $this->assertSame(['ov', '[1,5)', true], [$ov->operator, $ov->value, $ov->negated]);
        $this->assertSame(['fts', 'english', 'fat cat'], [$fts->operator, $fts->config, $fts->value]);
        $this->assertSame(['wfts', null], [$wfts->operator, $wfts->config]);
        $this->assertTrue($imatch->isExtended());
        $this->assertFalse((new Condition('a', 'eq', '1'))->isExtended());
    }

    public function test_array_literals_inside_logic_trees(): void
    {
        $query = $this->parser->parse('or=(a.eq.1,b.cs.{x,y},c.ov."[1,5)",d.cd.{"k":[1,2]},e.fts(simple).w)');

        $group = $query->filters->children[0];
        $this->assertInstanceOf(LogicGroup::class, $group);
        $this->assertTrue($group->hasExtended());
        $this->assertSame(1, $group->depth());
        $this->assertSame(['1', '{x,y}', '[1,5)', '{"k":[1,2]}', 'w'], array_map(fn ($child) => $child->value, $group->children));
        $this->assertSame('simple', $group->children[4]->config);

        $this->assertSame(2, $this->parser->parse('or=(a.eq.1,and(b.eq.2,c.eq.3))')->filters->children[0]->depth());
    }

    public function test_inner_joins_hints_and_embedded_modifiers(): void
    {
        $query = $this->parser->parse('select=*,posts!inner(*),author:users!author_id(name),tags!left(name)&posts.title=eq.x&posts.order=id.desc&posts.limit=3&posts.not.or=(a.eq.1,b.eq.2)&author.name=ilike.*a*');

        [, $posts, $author, $tags] = $query->select;
        $this->assertSame(['posts', true, null, 'posts'], [$posts->name, $posts->inner, $posts->hint, $posts->relation()]);
        $this->assertSame(['users', false, 'author_id', 'author_id', 'author'], [$author->name, $author->inner, $author->hint, $author->relation(), $author->outputKey()]);
        $this->assertFalse($tags->inner);
        $this->assertSame(['posts', 'author_id', 'tags'], $query->embeddedPaths());

        $this->assertSame(['posts', 'author'], array_keys($query->embedded));
        $this->assertCount(2, $query->embedded['posts']->filters);
        $this->assertTrue($query->embedded['posts']->filters[1]->negated);
        $this->assertSame('desc', $query->embedded['posts']->order[0]->direction);
        $this->assertSame(3, $query->embedded['posts']->limit);
        $this->assertTrue($query->filters->isEmpty());
    }

    public function test_malformed_input_is_a_parse_error(): void
    {
        foreach (['name=Alpha', 'or=(a.eq.1', 'order=name.sideways', 'select=a(b', 'id=in.1,2', 'body=fts(a b).x', 'body=fts(a;b).x', 'name=eq(any).x', 'select=a!inner', 'select=a!x!y(*)', 'or=(a.cs.{x)', 'posts.limit=x', 'a.b-c.d=eq.1'] as $queryString) {
            try {
                $this->parser->parse($queryString);
                $this->fail("{$queryString} should not parse");
            } catch (RestException $exception) {
                $this->assertSame('PGRST100', $exception->errorCode, $queryString);
            }
        }
    }
}
