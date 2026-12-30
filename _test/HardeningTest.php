<?php

namespace dokuwiki\plugin\tag\test;

use dokuwiki\Search\Indexer;
use DokuWikiTest;

/**
 * Security, hardening, performance, and PHP 8.5 compatibility tests for the tag plugin
 *
 * @group plugin_tag
 * @group plugins
 */
class HardeningTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['tag'];

    protected function indexPage(string $id, string $text): void
    {
        saveWikiText($id, $text, 'test');
        (new Indexer())->addPage($id);
    }

    public function testLookupTaggedPagesExactMatchAndUnknownTags(): void
    {
        $this->indexPage('t_alpha', '{{tag>alpha shared}}');
        $this->indexPage('t_alpha_two', '{{tag>alpha_two}}');
        $this->indexPage('t_beta', '{{tag>beta shared}}');

        /** @var \helper_plugin_tag $helper */
        $helper = plugin_load('helper', 'tag');

        // Exact match only: 'a*' must NOT wildcard-match alpha or alpha_two!
        $raw = new class extends \helper_plugin_tag {
            public function getPluginName() { return 'tag'; }
            public function exposeLookup(array $tags): array
            {
                return $this->lookupTaggedPages($tags);
            }
        };
        $lookedUp = $raw->exposeLookup(['alpha', 'missing', 'a*']);
        $this->assertSame(['t_alpha'], $lookedUp['alpha']);
        $this->assertSame([], $lookedUp['missing']);
        $this->assertSame([], $lookedUp['a*'], 'lookupTaggedPages must not perform wildcard expansion');

        // tagOccurrences with explicit list & with allTags=true
        $occ = $helper->tagOccurrences(['alpha', 'missing'], null, false);
        $this->assertSame(['alpha' => 1], $occ);

        $all = $helper->tagOccurrences([], null, true);
        $this->assertSame(1, $all['alpha']);
        $this->assertSame(1, $all['alpha_two']);
        $this->assertSame(1, $all['beta']);
        $this->assertSame(2, $all['shared']);
    }

    public function testLeadingAndOrNegationQueriesMatchCorrectly(): void
    {
        $this->indexPage('p_both', '{{tag>mytag test2tag}}');
        $this->indexPage('p_neg', '{{tag>mytag negative_tag}}');
        $this->indexPage('p_third', '{{tag>third_tag}}');

        /** @var \helper_plugin_tag $helper */
        $helper = plugin_load('helper', 'tag');

        $ids = static fn(array $pages): array => array_values(array_column($pages, 'id'));

        $this->assertSame(['p_both'], $ids($helper->getTopic('', null, '+mytag +test2tag')));
        $bothOrThird = $ids($helper->getTopic('', null, '+test2tag third_tag'));
        sort($bothOrThird);
        $this->assertSame(['p_both', 'p_third'], $bothOrThird);

        $notNeg = $ids($helper->getTopic('', null, '-negative_tag'));
        $this->assertContains('p_both', $notNeg);
        $this->assertContains('p_third', $notNeg);
        $this->assertNotContains('p_neg', $notNeg);

        $this->assertSame(['p_both'], $ids($helper->getTopic('', null, 'mytag -negative_tag')));

        // Leading +tag must NOT call getIndexedPages() to load the whole wiki
        $spy = new class extends \helper_plugin_tag {
            public int $allPagesCalls = 0;
            protected function getIndexedPages()
            {
                $this->allPagesCalls++;
                return parent::getIndexedPages();
            }
        };
        $this->assertSame(['p_both'], $spy->getIndexedPagesMatchingTagQuery(['+mytag', '+test2tag']));
        $this->assertSame(0, $spy->allPagesCalls, 'leading +tag must not scan all indexed pages');
    }

    public function testPhp85NullAndEmptyEdgeCasesEmitNoWarnings(): void
    {
        global $USERINFO;
        $origUserinfo = $USERINFO;

        try {
            $helper = new class extends \helper_plugin_tag {
                public function getPluginName() { return 'tag'; }
                public function exposeGetTags(string $id): array
                {
                    return $this->getTagsFromPageMetadata($id);
                }
                public function exposeReplace(string $tag): string
                {
                    return $this->replacePlaceholders($tag);
                }
                public function exposeUniqueKey($key, array $result)
                {
                    return $this->uniqueKey($key, $result);
                }
            };

            $this->assertSame('', $helper->tagLinks([]));
            $this->assertStringContainsString('alpha', $helper->tagLinks([1 => 'alpha']));
            $this->assertIsArray($helper->tagOccurrences(['alpha'], 'not-an-array'));
            $this->assertIsArray($helper->tagOccurrences(['alpha'], []));
            $this->assertSame([], $helper->exposeGetTags('nonexistent_page_without_meta'));
            $this->assertSame([], $helper->getTopic('', null, '!!! + -'));
            $this->assertSame([], $helper->getIndexedPagesMatchingTagQuery(['', '+', '-']));
            $this->assertSame('', $helper->exposeUniqueKey(null, []));

            $USERINFO = [];
            $this->assertSame('', $helper->exposeReplace('@GROUP@'));
        } finally {
            $USERINFO = $origUserinfo;
        }
    }

    public function testShowtagRejectsEmptyAndNegationOnlyQueriesAndCapsResults(): void
    {
        global $INPUT, $lang;

        $spyHelper = new class extends \helper_plugin_tag {
            public array $calls = [];
            public function getPluginName() { return 'tag'; }
            public function getTopic($ns = '', $num = null, $tagquery = '')
            {
                $this->calls[] = ['ns' => $ns, 'num' => $num, 'tag' => $tagquery];
                return [];
            }
        };

        $fakePagelist = new class {
            public function setFlags($f) {}
            public function startList() {}
            public function addPage($p) {}
            public function finishList() { return ''; }
        };

        $action = new class($spyHelper, $fakePagelist) extends \action_plugin_tag {
            private $h;
            private $pl;
            public function __construct($h, $pl) { $this->h = $h; $this->pl = $pl; }
            public function getPluginName() { return 'tag'; }
            public function loadHelper($name, $msg = true)
            {
                if ($name === 'tag') return $this->h;
                if ($name === 'pagelist') return $this->pl;
                return null;
            }
        };

        try {
            foreach (['', '   ', '-nonexistent', '-nonexistent bar', '-nonexistent +bar', '+++', '!!!'] as $badTag) {
                $INPUT->set('tag', $badTag);
                $INPUT->set('ns', '');
                $act = 'showtag';
                ob_start();
                $action->performTagAction(new \dokuwiki\Extension\Event('TPL_ACT_UNKNOWN', $act), []);
                $out = ob_get_clean();
                $this->assertStringContainsString($lang['nothingfound'], $out, "bad tag: $badTag");
            }
            $this->assertSame([], $spyHelper->calls, 'empty/leading-negation ?do=showtag must never call getTopic()');

            // Valid tag query cleans $ns, strips only leading $tagns:, and passes bounded result cap
            $INPUT->set('tag', 'tag:mytag');
            $INPUT->set('ns', ':Sub:NS:');
            $act = 'showtag';
            ob_start();
            $action->performTagAction(new \dokuwiki\Extension\Event('TPL_ACT_UNKNOWN', $act), []);
            ob_get_clean();

            $this->assertCount(1, $spyHelper->calls);
            $this->assertSame('mytag', $spyHelper->calls[0]['tag']);
            $this->assertSame('sub:ns', $spyHelper->calls[0]['ns']);
            $this->assertSame(\action_plugin_tag::MAX_SHOWTAG_RESULTS, $spyHelper->calls[0]['num']);

            // Substring 'mytag:sub' must NOT have 'tag:' stripped from the middle
            $INPUT->set('tag', 'mytag:sub');
            $INPUT->set('ns', '.');
            ob_start();
            $action->performTagAction(new \dokuwiki\Extension\Event('TPL_ACT_UNKNOWN', $act), []);
            ob_get_clean();
            $this->assertSame('mytag:sub', $spyHelper->calls[1]['tag']);
            $this->assertSame('.', $spyHelper->calls[1]['ns']);
        } finally {
            $INPUT->remove('tag');
            $INPUT->remove('ns');
        }
    }

    public function testTopicRenderSkipsMetadataCallsNocacheWhenEmptyAndResetsSortFlags(): void
    {
        $spyHelper = new class extends \helper_plugin_tag {
            public int $getTopicCalls = 0;
            public function getPluginName() { return 'tag'; }
            public function getTopic($ns = '', $num = null, $tagquery = '')
            {
                $this->getTopicCalls++;
                return [];
            }
            public function currentSort(): array
            {
                return ['sort' => $this->sort, 'sortorder' => $this->sortorder];
            }
        };
        $defaultSort = $spyHelper->currentSort();

        $topic = new class($spyHelper) extends \syntax_plugin_tag_topic {
            private $h;
            public function __construct($h) { $this->h = $h; }
            public function getPluginName() { return 'tag'; }
            public function loadHelper($name, $msg = true)
            {
                return $name === 'tag' ? $this->h : null;
            }
        };

        // 1. Metadata render must NOT call getTopic()
        $metaRenderer = new \Doku_Renderer_metadata();
        $this->assertFalse($topic->render('metadata', $metaRenderer, ['', 'mytag', []]));
        $this->assertSame(0, $spyHelper->getTopicCalls, 'metadata render must not execute getTopic()');

        // 2. Empty xhtml render must STILL call nocache() and restore sort flags
        $xhtmlRenderer = new \Doku_Renderer_xhtml();
        $this->assertTrue($xhtmlRenderer->info['cache']);
        $topic->render('xhtml', $xhtmlRenderer, ['', 'nonexistent_tag', ['sortkey=mdate', 'sortorder=descending']]);
        $this->assertFalse($xhtmlRenderer->info['cache'], 'empty topic result must still disable cache');
        $this->assertSame($defaultSort, $spyHelper->currentSort(), 'sort flags must not leak across calls');
    }

    public function testTagLinkDoesNotLeakUnreadableOrHiddenTagPage(): void
    {
        global $conf;
        $origUseHeading = $conf['useheading'];
        $origHidePages = $conf['hidepages'];
        $conf['useheading'] = 1;
        $conf['hidepages'] = '^:hidden_tag:';

        try {
            // _test/conf/acl.auth.php already denies "private:* @ALL 0"
            // Render metadata so .meta files carry the headings for p_get_first_heading($tag, false)
            saveWikiText('private:secret', '====== Top Secret Tag Title ======', 'test');
            p_get_metadata('private:secret');
            saveWikiText('hidden_tag:cloaked', '====== Hidden Tag Title ======', 'test');
            p_get_metadata('hidden_tag:cloaked');
            saveWikiText('tag:publictag', '====== Public Tag Title ======', 'test');
            p_get_metadata('tag:publictag');

            // Unreadable ACL tag page
            $privHelper = new class extends \helper_plugin_tag {
                public function getPluginName() { return 'tag'; }
                public function __construct()
                {
                    parent::__construct();
                    $this->namespace = 'private';
                }
            };
            $privLink = $privHelper->tagLink('secret');
            $this->assertStringContainsString('do=showtag', $privLink);
            $this->assertStringNotContainsString('Top Secret Tag Title', $privLink);

            // Hidden tag page
            $hiddenHelper = new class extends \helper_plugin_tag {
                public function getPluginName() { return 'tag'; }
                public function __construct()
                {
                    parent::__construct();
                    $this->namespace = 'hidden_tag';
                }
            };
            $hiddenLink = $hiddenHelper->tagLink('cloaked');
            $this->assertStringContainsString('do=showtag', $hiddenLink);
            $this->assertStringNotContainsString('Hidden Tag Title', $hiddenLink);

            // Readable public tag page still links directly with heading
            $pubHelper = new class extends \helper_plugin_tag {
                public function getPluginName() { return 'tag'; }
                public function __construct()
                {
                    parent::__construct();
                    $this->namespace = 'tag';
                }
            };
            $pubLink = $pubHelper->tagLink('publictag');
            $this->assertStringNotContainsString('do=showtag', $pubLink);
            $this->assertStringContainsString('Public Tag Title', $pubLink);
        } finally {
            $conf['useheading'] = $origUseHeading;
            $conf['hidepages'] = $origHidePages;
        }
    }

    public function testCountAndSearchtagsEmptyInputSafety(): void
    {
        global $INPUT;

        $count = new \syntax_plugin_tag_count();
        $renderer = new \Doku_Renderer_xhtml();
        $this->assertTrue($count->render('xhtml', $renderer, [[], null]));

        $search = new class extends \syntax_plugin_tag_searchtags {
            public function getPluginName() { return 'tag'; }
            public function exposeTagSearchString(): ?string
            {
                $m = new \ReflectionMethod(\syntax_plugin_tag_searchtags::class, 'getTagSearchString');
                return $m->invoke($this);
            }
        };

        try {
            // Nested array POST value must not trigger Array-to-string warning
            $INPUT->post->set('plugin__tag_search_tags', ['', ['nested'], 'alpha', '-beta']);
            $this->assertSame('alpha -beta ', $search->exposeTagSearchString());

            // Negation-only searchtags POST must return null (no full-wiki scan)
            $INPUT->post->set('plugin__tag_search_tags', ['-nonexistent']);
            $this->assertNull($search->exposeTagSearchString());
        } finally {
            $INPUT->post->remove('plugin__tag_search_tags');
        }
    }

    public function testTagAndTagpageDisableCacheOnlyForRestrictedTagPages(): void
    {
        global $conf, $INPUT, $USERINFO;
        $origUseHeading = $conf['useheading'];
        $origNs = $conf['plugin']['tag']['namespace'] ?? null;
        $origUser = $INPUT->server->str('REMOTE_USER');
        $origUserinfo = $USERINFO;

        try {
            $conf['useheading'] = 1;
            $conf['plugin']['tag']['namespace'] = 'private';
            /** @var \helper_plugin_tag $helper */
            $helper = plugin_load('helper', 'tag');
            $origHelperNs = $helper->namespace;
            $helper->namespace = 'private';
            saveWikiText('private:secret', '====== Top Secret Tag Title ======', 'test');
            p_get_metadata('private:secret');

            saveWikiText('public_with_tag', '{{tag>secret}} {{tagpage>secret}}', 'test');

            // 1. Admin renders the public page first
            $INPUT->server->set('REMOTE_USER', 'testuser');
            $USERINFO = ['grps' => ['admin']];
            $adminHtml = p_wiki_xhtml('public_with_tag');
            $this->assertStringContainsString('Top Secret Tag Title', $adminHtml);

            // 2. Anonymous visitor renders the same public page: must NOT receive admin's cached link/title!
            $INPUT->server->remove('REMOTE_USER');
            $USERINFO = null;
            $anonHtml = p_wiki_xhtml('public_with_tag');
            $this->assertStringNotContainsString('Top Secret Tag Title', $anonHtml);
            $this->assertStringContainsString('do=showtag', $anonHtml);

            // 3. Public tag page must remain cacheable (no unnecessary nocache)
            $conf['plugin']['tag']['namespace'] = 'tag';
            saveWikiText('tag:open', '====== Open Tag ======', 'test');
            p_get_metadata('tag:open');
            $helper->namespace = 'tag';
            $r = new \Doku_Renderer_xhtml();
            (new \syntax_plugin_tag_tag())->render('xhtml', $r, ['open']);
            $this->assertTrue($r->info['cache'], 'public tag page must keep XHTML caching enabled');
        } finally {
            if (isset($helper, $origHelperNs)) {
                $helper->namespace = $origHelperNs;
            }
            $conf['useheading'] = $origUseHeading;
            if ($origNs === null) {
                unset($conf['plugin']['tag']['namespace']);
            } else {
                $conf['plugin']['tag']['namespace'] = $origNs;
            }
            if ($origUser !== '') {
                $INPUT->server->set('REMOTE_USER', $origUser);
            } else {
                $INPUT->server->remove('REMOTE_USER');
            }
            $USERINFO = $origUserinfo;
        }
    }

    public function testTagRefineAndBeautifyKeywordsEdgeCases(): void
    {
        global $ID;
        /** @var \helper_plugin_tag $helper */
        $helper = plugin_load('helper', 'tag');

        // tagRefine with punctuation-only query must return [] (not all pages)
        $this->assertSame([], $helper->tagRefine([['id' => 't_alpha']], '!!! + -'));

        // beautifyKeywordsInMetaHeader with missing content must not warn
        saveWikiText('kw_page', '{{tag>my_tag}}', 'test');
        p_get_metadata('kw_page');
        $origId = $ID;
        $ID = 'kw_page';
        try {
            $data = ['meta' => [['name' => 'keywords']]];
            (new \action_plugin_tag())->beautifyKeywordsInMetaHeader(
                new \dokuwiki\Extension\Event('TPL_METAHEADER_OUTPUT', $data)
            );
            $this->assertArrayNotHasKey('content', $data['meta'][0]);
        } finally {
            $ID = $origId;
        }
    }
}
