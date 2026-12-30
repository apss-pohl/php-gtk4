/**
 * Cancels the download. Once it is over - done, failed, or cancelled already - there is nothing
 * left to cancel, and this throws a `LogicException`: WebKit would end the process. That holds in
 * a ::failed or ::finished handler too.
 */
if (download_is_over(self)) {
  zend_throw_exception(spl_ce_LogicException, "cancel(): the download is over already", 0);
  RETURN_THROWS();
}
