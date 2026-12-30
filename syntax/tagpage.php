<?php

use dokuwiki\Extension\SyntaxPlugin;
use dokuwiki\Parsing\Handler;

/**
 * Tag Plugin: Display a link to the listing of all pages with a certain tag.
 *
 * Usage: {{tagpage>mytag[&dynamic][|title]}}
 *
 * @license  GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author   Matthias Schulte <dokuwiki@lupo49.de>
 */
/** Tagpage syntax, allows to link to a given tag */
class syntax_plugin_tag_tagpage extends SyntaxPlugin
{
    /**
     * @return string Syntax type
     */
    public function getType()
    {
        return 'substition';
    }

    /**
     * @return int Sort order
     */
    public function getSort()
    {
        return 305;
    }

    /**
     * @return string Paragraph type
     */
    public function getPType()
    {
        return 'normal';
    }

    /**
     * @param string $mode Parser mode
     */
    public function connectTo($mode)
    {
        $this->Lexer->addSpecialPattern('\{\{tagpage>.*?\}\}', $mode, 'plugin_tag_tagpage');
    }

    /**
     * Handle matches of the count syntax
     *
     * @param string          $match The match of the syntax
     * @param int             $state The state of the handler
     * @param int             $pos The position in the document
     * @param Handler $handler The handler
     * @return array Data for the renderer
     */
    public function handle($match, $state, $pos, Handler $handler)
    {
        $params = [];
        $match = trim(substr($match, 10, -2)); // get given tag
        $match = array_pad(explode('|', $match, 2), 2, ''); // split to tags, link name and options
        $params['title'] = $match[1];
        [$tag, $flag] = array_pad(explode('&', $match[0], 2), 2, '');
        $params['dynamic'] = ($flag == 'dynamic');
        $params['tag'] = trim($tag);

        return $params;
    }

    /**
     * Render xhtml output
     *
     * @param string         $format      Renderer mode (supported modes: xhtml)
     * @param Doku_Renderer  $renderer  The renderer
     * @param array          $data      The data from the handler function
     * @return bool If rendering was successful.
     */
    public function render($format, Doku_Renderer $renderer, $data)
    {
        if ($data['tag'] === '') return false;

        if ($format == "xhtml") {
            /** @var helper_plugin_tag $helper */
            if (!$helper = $this->loadHelper('tag')) {
                return false;
            }

            if ($data['dynamic'] || $helper->hasRestrictedTagPages([$data['tag']])) {
                // deactivate (renderer) cache for dynamic links or restricted tag pages
                $renderer->nocache();
            }

            $renderer->doc .= $helper->tagLink($data['tag'], $data['title'], $data['dynamic']);
            return true;
        }
        return false;
    }
}
