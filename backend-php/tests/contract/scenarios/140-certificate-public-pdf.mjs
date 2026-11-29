export default [{ name: 'released public certificate PDF and missing-file regeneration', steps: [
  { path: '/api/verify/$RUNxxxxxxxxxxxxxxxx', as: 'anonymous', expectStatus: 200, expectJson: { 'result.valid': true, 'result.downloadable': true } },
  { path: '/api/verify/$RUNxxxxxxxxxxxxxxxx/pdf', as: 'anonymous', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
]}]
