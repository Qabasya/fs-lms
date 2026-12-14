<?php
/**
 * Закрывающая часть bare-шелла контрольной/экзамена (Эпик 15, T15.1) —
 * парная к attempt-shell-header.php.
 *
 * @package FS LMS
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>
<?php if ( $assessment->kind->isHybridExam() ) : ?>
	<div class="toast fs-exam-toast" id="fsToast" role="alert" aria-atomic="true">
		<?php echo \Inc\Enums\Ui\Icon::Cross->svg( 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<span></span>
	</div>
<?php endif; ?>
<?php wp_footer(); ?>
</body>
</html>
