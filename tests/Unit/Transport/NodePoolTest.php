<?php

declare(strict_types=1);

use Fledge\Elasticsearch\Client\Exceptions\NoNodeAvailableException;
use Fledge\Elasticsearch\Transport\Node;
use Fledge\Elasticsearch\Transport\NodePool;

it('parses hosts with the native URI parser', function (): void {
    $node = Node::fromHost('https://elastic:p%40ss@es.example.com/prefix/');

    expect($node->origin())->toBe('https://es.example.com:443')
        ->and($node->url('/_search?q=1'))->toBe('https://es.example.com:443/prefix/_search?q=1')
        ->and($node->username)->toBe('elastic')
        ->and($node->password)->toBe('p@ss')
        ->and(Node::fromHost('localhost')->origin())->toBe('http://localhost:9200')
        ->and(Node::fromHost('127.0.0.1:9201')->origin())->toBe('http://127.0.0.1:9201');
});

it('rejects unsupported schemes', function (): void {
    Node::fromHost('ftp://es.example.com');
})->throws(InvalidArgumentException::class);

it('hands out nodes round-robin', function (): void {
    $pool = new NodePool(['http://a:9200', 'http://b:9200'], shuffle: false);

    expect([$pool->nextNode()->host, $pool->nextNode()->host, $pool->nextNode()->host])->toBe(['a', 'b', 'a']);
});

it('skips a dead node until its resurrect window passes', function (): void {
    $now = 100.0;
    $pool = new NodePool(['http://a:9200', 'http://b:9200'], 5.0, function () use (&$now): float {
        return $now;
    }, shuffle: false);

    $a = $pool->nextNode();
    $pool->markDead($a);

    expect($pool->nextNode()->host)->toBe('b')
        ->and($pool->nextNode()->host)->toBe('b');

    $now = 105.0;

    expect($pool->nextNode()->host)->toBe('a')
        ->and($a->alive)->toBeTrue();
});

it('hands out the node due soonest when every node is dead, so a pool never blacks out', function (): void {
    $now = 0.0;
    $pool = new NodePool(['http://a:9200', 'http://b:9200'], 5.0, function () use (&$now): float {
        return $now;
    }, shuffle: false);

    $a = $pool->nextNode();
    $b = $pool->nextNode();
    $pool->markDead($a);
    $now = 1.0;
    $pool->markDead($b);

    expect($pool->nextNode())->toBe($a)
        ->and($a->alive)->toBeFalse()
        ->and($pool->nextNode())->toBe($a);

    $now = 2.0;
    $pool->markDead($a);

    expect($pool->nextNode())->toBe($b);
});

it('keeps handing out a single dead node, then revives it after its window', function (): void {
    $now = 0.0;
    $pool = new NodePool(['http://only:9200'], 2.0, function () use (&$now): float {
        return $now;
    });

    $pool->markDead($pool->nextNode());

    expect($pool->nextNode()->host)->toBe('only')
        ->and($pool->nodes()[0]->alive)->toBeFalse();

    $now = 2.5;

    expect($pool->nextNode()->alive)->toBeTrue();
});

it('throws without hosts', function (): void {
    (new NodePool([]))->nextNode();
})->throws(NoNodeAvailableException::class, 'No Elasticsearch hosts are configured.');
