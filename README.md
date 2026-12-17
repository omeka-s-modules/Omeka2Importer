# Omeka Classic Importer

Import items from an Omeka Classic site into Omeka S. The importer can import from Omeka Classic sites running version 2.0 or higher.

See the [Omeka S user manual](http://omeka.org/s/docs/user-manual/modules/omekaCimporter/) for user documentation.

## Installation

See general end user documentation for [Installing a module](http://omeka.org/s/docs/user-manual/modules/#installing-modules)

## Attached file pagination

The importer requests successive pages of an item's Classic files until the API
returns an empty page. This avoids silently omitting files when the source
limits the number returned per page. Every file must identify the requested
item, and when Classic supplies its `Omeka-Total-Results` header, an empty page
before that total is reached fails the job. Servers that omit the header retain
the empty-page fallback. Cancellation during file pagination stops before the
affected item is written.

The default safety budget is 10,000 nonempty pages per item. This is a page
request limit, not a file-count limit; the number of files it permits depends
on the server's page size. Increase the job argument `filePageLimit` for
sources that need a larger request budget. Failed or malformed responses,
duplicate file IDs, or reaching the page budget fail the job instead of
importing an incomplete item. Previously imported items are not rolled back;
do not assume rerunning an import will recover missing media. Changes to source
records during pagination can still affect the results.

The standalone mocked regression tests can be run with
`php tests/pagination.php`. They do not replace a live Omeka S integration test.

# Copyright
Omeka Classic Importer is Copyright © 2015-present Corporation for Digital Scholarship, Vienna, Virginia, USA http://digitalscholar.org

The Corporation for Digital Scholarship distributes the Omeka source code
under the GNU General Public License, version 3 (GPLv3). The full text
of this license is given in the license file.

The Omeka name is a registered trademark of the Corporation for Digital Scholarship.

Third-party copyright in this distribution is noted where applicable.

All rights not expressly granted are reserved.

