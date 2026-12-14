"""Links into a running CiviCRM, civicrm:<path> and handbook:<manual>/<page>, stay text on the site.

The handbook extension turns them into addresses of the site it runs on; a published manual has none."""

from markdown.extensions import Extension
from markdown.treeprocessors import Treeprocessor

SCHEMES = ("civicrm:", "handbook:")


class AppLinkTreeprocessor(Treeprocessor):
    def run(self, root):
        for link in root.iter("a"):
            if link.get("href", "").startswith(SCHEMES):
                link.tag = "span"
                link.attrib.clear()


class AppLinkExtension(Extension):
    def extendMarkdown(self, md):
        md.treeprocessors.register(AppLinkTreeprocessor(md), "civikitchen_applinks", 0)


def makeExtension(**kwargs):
    return AppLinkExtension(**kwargs)
