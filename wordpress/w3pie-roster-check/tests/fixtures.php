<?php
/**
 * A roster page like the one on w3pie.org, for tests.
 */

function w3pie_test_page() {
	return <<<HTML
<!-- wp:heading -->
<h2 class="wp-block-heading">Members of UARC – W3PIE</h2>
<!-- /wp:heading -->

<!-- wp:table {"className":"is-style-stripes"} -->
<figure class="wp-block-table is-style-stripes"><table class="has-fixed-layout"><thead><tr><th>#</th><th>Last</th><th>First</th><th>Call</th><th>GMRS</th><th>Category</th><th>Anniversary</th></tr></thead><tbody><tr><td>1</td><td>Aesoph</td><td>Michael</td><td>KC3GMG</td><td></td><td>General</td><td></td></tr><tr><td>2</td><td>Alviar</td><td>Tony</td><td>KA3VOR</td><td>WRWQ734</td><td>Extra</td><td></td></tr><tr><td>3</td><td>Barchiesi</td><td>Stephen</td><td><strong>KB3IVK</strong></td><td></td><td>Genera;</td><td>2/4/2026</td></tr><tr><td>4</td><td>O&#8217;Neil</td><td>Mary&nbsp;Ann</td><td>KD3ONE</td><td></td><td>Technitian</td><td></td></tr><tr><td>5</td><td>Poland</td><td>Harold</td><td>KB3OQH</td><td></td><td>Advanced</td><td></td></tr><tr><td>6</td><td>Poland</td><td>Harold</td><td>KB3OQH</td><td></td><td>Advanced</td><td></td></tr></tbody></table></figure>
<!-- /wp:table -->

<!-- wp:paragraph -->
<p>Not all members are pictured.</p>
<!-- /wp:paragraph -->
HTML;
}
