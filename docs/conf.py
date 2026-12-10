# Configuration file for the Sphinx documentation builder.
# https://www.sphinx-doc.org/en/master/usage/configuration.html

import html
import re

from docutils import nodes

project = "Kinetis"
copyright = "2026, Alon Noy"
author = "Alon Noy"
release = "1.0.0-dev"

extensions = [
    "myst_parser",
    "sphinx_copybutton",
    "sphinx_design",
    "sphinxext.opengraph",
    "sphinx_sitemap",
    "sphinx.ext.intersphinx",
]

myst_enable_extensions = [
    "colon_fence",
    "deflist",
    "fieldlist",
    "substitution",
    "tasklist",
]

# Auto-generates an #anchor-slug for every heading up to this depth, so
# in-page links like [text](#some-heading) resolve without each heading
# needing an explicit {#custom-id}.
myst_heading_anchors = 4

source_suffix = {
    ".md": "markdown",
}

exclude_patterns = ["_build", "baseline", "tools", "Thumbs.db", ".DS_Store"]


def setup(app):
    # Pygments' stock PHP lexer only starts highlighting inside a literal
    # `<?php` tag: a bare snippet (a `use` statement plus a class body, no
    # opening tag) gets lexed as plain HTML/text instead, so every token
    # falls into the generic "Other" class and renders with no color at
    # all. Most code-block snippets on this site are deliberately partial
    # fragments, not complete files, so they don't have one. Registering
    # the lexer with startinline=True treats the whole block as PHP
    # unconditionally, regardless of whether a `<?php` tag is present.
    from pygments.lexers.php import PhpLexer
    from sphinx.highlighting import lexers

    lexers["php"] = PhpLexer(startinline=True)

    # Runs before sphinxext-opengraph's own handler (default priority 500).
    app.connect("html-page-context", _page_description, priority=400)


# -- Page descriptions ---------------------------------------------------------
# sphinxext-opengraph builds <meta name="description"> and og:description by
# stripping every text node and re-inserting a space only before text that
# does not start with punctuation, so the source's own spacing around inline
# code and links is lost ("kinetis-amphp(see", "connection( DB_"). This
# handler builds the same description from the same nodes, keeping the
# source's whitespace, and hands it to the extension through its supported
# inputs: an og:description page field, which it copies over its own tag,
# and a description metatag, which stops it adding one.


def _page_description(app, pagename, templatename, context, doctree):
    if doctree is None or app.builder.name == "epub":
        return

    fields = context.get("meta") or {}
    if "ogp_disable" in fields:
        return

    try:
        length = int(fields.get("ogp_description_length", app.config.ogp_description_length))
    except ValueError:
        length = app.config.ogp_description_length

    # The page title as the extension compares it: all its text, and only
    # the text outside its markup.
    title = context.get("title") or ""
    titles = {
        html.unescape(re.sub(r"<[^>]*>", "", title)),
        html.unescape(re.sub(r"<([a-zA-Z0-9]+)\b[^>]*>.*?</\1>", "", title)),
    }
    description = _DescriptionVisitor(doctree, length, titles).describe()

    if not description:
        return

    content = html.escape(description, quote=True)

    if "og:description" not in fields:
        context["meta"] = {**fields, "og:description": content}

    metatags = context.get("metatags", "")
    if app.config.ogp_enable_meta_description and not re.search(
        r'<meta\b[^>]*\bname="description"', metatags
    ):
        context["metatags"] = metatags + f'<meta name="description" content="{content}" />\n'


class _DescriptionVisitor(nodes.NodeVisitor):
    """The extension's description rules, with the text's own whitespace.

    Admonitions, comments, raw nodes and code blocks are skipped, the page
    title is dropped, a title is followed by ":", list items by ",", a list
    by ".", and a nested list starts with "-". The result is cut to the
    configured length with a closing "...".
    """

    def __init__(self, document, length, titles):
        super().__init__(document)
        self.length = length
        self.titles = titles
        self.text = ""
        self.list_level = 0
        self.first_title_seen = False
        self.result = None

    def describe(self):
        self.document.walkabout(self)

        return self.result if self.result is not None else self._normalized()

    def _normalized(self):
        return re.sub(r"\s+", " ", self.text).strip()

    def _separator(self, mark):
        self.text = self.text.rstrip() + mark + " "

    def dispatch_visit(self, node):
        if self.result is not None:
            raise nodes.StopTraversal

        if isinstance(node, (nodes.Admonition, nodes.Invisible, nodes.raw, nodes.literal_block)):
            raise nodes.SkipNode

        if isinstance(node, nodes.Sequential):
            self.list_level += 1
            if self.list_level > 1:
                self.text += " - "

        if isinstance(node, nodes.title) and not self.first_title_seen:
            self.first_title_seen = True
            if node.astext() in self.titles:
                raise nodes.SkipNode

        if not node.children:
            self.text += node.astext()

    def dispatch_departure(self, node):
        if self.result is not None:
            return

        if isinstance(node, nodes.title):
            self._separator(":")
        elif isinstance(node, nodes.Part):
            self._separator(",")
        elif isinstance(node, nodes.Sequential):
            self.text = self.text.rstrip().removesuffix(",")
            self._separator(".")
            self.list_level -= 1
        elif isinstance(node, nodes.TextElement) and not isinstance(node, nodes.Inline):
            # A block (a paragraph, a term) ends: the next text starts a
            # new word even where the source has no whitespace between them.
            self.text += " "

        normalized = self._normalized()
        if len(normalized) > self.length:
            cut = normalized[: self.length]
            self.result = cut[:-3] + "..." if self.length >= 3 else cut


# -- HTML output -------------------------------------------------------------

html_theme = "kinetis_website_theme"
html_static_path = ["_static"]
# Copied verbatim to the build root (not under _static/), which is served
# under /docs/, so this is /docs/llms.txt: the flat, plain-text index AI
# coding tools look for, per https://llmstxt.org's convention. The
# site-root /llms.txt belongs to kinetis-website.
html_extra_path = ["_extra"]
html_css_files = ["custom.css"]
# No _sources/*.md.txt copies: search engines index them as duplicate
# pages, and a plain-text file cannot carry a noindex tag.
html_copy_source = False
html_show_sourcelink = False
# No logo or favicon is set here: the theme supplies the navbar logo and
# the links to kinetis-website's own /assets/favicon.* files.
html_title = "Kinetis"

# The real, deployed URL, required by sphinx-sitemap to build sitemap.xml
# and consulted by sphinxext-opengraph for canonical/OG URLs below. Sphinx
# itself uses it to emit a <link rel="canonical"> on every page. Served
# under kinetis-website's own domain at a /docs/ prefix, not a separate
# docs.kinetis.dev subdomain: the trailing slash matters here exactly as
# it would for a bare-domain baseurl, since everything else (sitemap
# entries, canonical links, OG URLs) is built by joining onto it.
html_baseurl = "https://kinetis.dev/docs/"

# -- Open Graph / social previews --------------------------------------------
# sphinxext-opengraph auto-generates <meta name="description"> plus
# og:*/twitter:* tags per page from each page's own first paragraph; no
# per-page front matter needed. ogp_social_cards (matplotlib-rendered
# per-page preview images) is left unset: the real logo below is enough,
# and pulling in matplotlib for this alone isn't worth the weight.
ogp_site_url = html_baseurl
ogp_site_name = "Kinetis"
ogp_image = "_static/og-image.png"
# A real PNG rendered from the actual logo.svg (rsvg-convert -w 800 -h 840),
# not a fabricated banner; it matches the source SVG's own 400x420 viewBox.
# twitter:card defaults to "summary" (a square-ish preview) rather than
# "summary_large_image", which expects a 1200x630 banner this image isn't.

# -- Sitemap ------------------------------------------------------------------
# Written to sitemap.xml at the build root; html_baseurl above is all it
# needs. kinetis-website's /robots.txt points crawlers at
# https://kinetis.dev/sitemap.xml, a sitemap index that lists
# /docs/sitemap.xml.
sitemap_url_scheme = "{link}"
sitemap_excludes = [
    "agent-workflow.html",
    "application-recipes.html",
    "agent-correctness.html",
]

# -- Intersphinx --------------------------------------------------------------
# Only explicit inv:vector:... links resolve against the live Vector
# inventory; with every reftype disabled, a plain {doc} or {ref} stays
# local. Links into the Vector docs stay absolute URLs: these pages are
# also served as raw Markdown through mcp-docs, where an inv: target would
# reach an agent as unresolvable text.
intersphinx_mapping = {"vector": ("https://kinetis.dev/vector/docs/", None)}
intersphinx_disabled_reftypes = ["*"]

# -- LaTeX / PDF output ------------------------------------------------------
# `make latexpdf`: theme choice above only affects HTML; this section is
# what actually controls the printed/PDF output.

latex_engine = "xelatex"
latex_elements = {
    "papersize": "letterpaper",
    "pointsize": "10pt",
}
latex_documents = [
    ("index", "kinetis.tex", "Kinetis Documentation", author, "manual"),
]
# Not setting latex_logo: it's an SVG, and LaTeX's default image handling
# doesn't render SVG directly (needs Inkscape + shell-escape wired up), and a
# PNG/PDF export of the logo would need to be added before PDF output is
# actually exercised. PDF/print is a stated long-run goal, not verified yet;
# the HTML build is what's been built and checked so far.
