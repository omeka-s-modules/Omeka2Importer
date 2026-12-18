# Omeka Classic Importer

Import items from an Omeka Classic site into Omeka S. Classic 2.1 and later
include a built-in REST API. Classic 2.0 would require an API-compatible
extension; its file representation has not been verified.

See the [Omeka S user manual](http://omeka.org/s/docs/user-manual/modules/omekaCimporter/) for user documentation.

## Installation

See general end user documentation for [Installing a module](http://omeka.org/s/docs/user-manual/modules/#installing-modules)

## Attached file pagination

The importer requests successive pages of an item's Classic files until the API
returns an empty page. This avoids silently omitting files when the source
limits the number returned per page. Every file must identify the requested
item. When Classic supplies `Omeka-Total-Results`, the importer retains the
highest total observed across pages; an empty page before that total is reached
fails the job. Lower or missing totals do not reduce that requirement, and a
total below the number retrieved does not discard files. Servers that omit the
header retain the empty-page fallback. Cancellation during file pagination
stops before the affected item is written.

The default safety budget is 10,000 requests per item, including the terminal
empty-page request. An empty response on the last allowed request succeeds; a
nonempty response on that request fails because completeness is unconfirmed.
This is not a file-count limit; the number of files it permits depends on the
server's page size. Increase the job argument `filePageLimit` for sources that
need a larger request budget. Failed or malformed responses, duplicate file
IDs, or exhausting the request budget fail the job instead of importing an
incomplete item. Previously imported items are not rolled back;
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

