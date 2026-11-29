const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const authorEmail = 'review-portal-author-$RUN@example.test'
const reviewerEmail = 'review-portal-reviewer-$RUN@example.test'
const future = new Date(Date.now() + 3 * 86400000).toISOString()
const settings = {
  review_mode: 'double_blind', reviews_required: 2, max_submissions_per_author: null, max_abstract_words: 500,
  max_file_size_mb: 10, allowed_file_types: ['pdf', 'docx'], authors_see_review_comments: true,
  bidding_enabled: true, bidding_start_at: new Date(Date.now() - 3600000).toISOString(),
  bidding_end_at: new Date(Date.now() + 86400000).toISOString(), registration_requires_payment: false,
  session_attendance_enabled: true, certificate_min_sessions: 1, default_currency: 'NPR',
  review_reminders_enabled: true, review_reminder_days_before: [1], review_overdue_reminder_enabled: true,
}

export default [{
  name: 'reviewer bidding, auto assignment, reminders, review and decision',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, expectStatus: 200 },
    { method: 'POST', path: conf + '/tracks', as: 'convenor', body: { name: 'Review portal track' }, expectStatus: 201, save: { track: 'id' } },
    { method: 'PATCH', path: conf + '/settings', as: 'convenor', body: settings, expectStatus: 200 },
    { method: 'PUT', path: conf + '/deadlines', as: 'convenor', body: { deadlines: [{ deadline_type: 'abstract_submission', opens_at: new Date(Date.now() - 3600000).toISOString(), closes_at: new Date(Date.now() + 86400000).toISOString() }] }, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Review Portal Author', email: authorEmail, password, phone: '9877777790', requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { path: conf + '/role-requests?status=pending', as: 'convenor', expectStatus: 200, save: { authorRequest: 'requests.0.id' } },
    { method: 'POST', path: '/api/role-requests/{{authorRequest}}/approve', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Review Portal Reviewer', email: reviewerEmail, password, phone: '9877777791', requested_role: 'reviewer', conference_id: '{{conf}}' }, expectStatus: 201 },
    { path: conf + '/role-requests?status=pending', as: 'convenor', expectStatus: 200, save: { reviewerRequest: 'requests.0.id' } },
    { method: 'POST', path: '/api/role-requests/{{reviewerRequest}}/approve', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: authorEmail, password, role: 'author', conference }, expectStatus: 200 },
    { method: 'POST', path: conf + '/submissions', as: 'author', body: { track_id: '{{track}}', title: 'Review portal paper', abstract: 'Synthetic review portal abstract.' }, expectStatus: 201, save: { submission: 'id' } },
    { method: 'POST', path: '/api/submissions/{{submission}}/submit', as: 'author', generatedIds: 'status_history', expectStatus: 200 },
    { path: '/api/reviewer/bids?conference_id={{conf}}', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'reviewer', body: { email: reviewerEmail, password, role: 'reviewer', conference }, expectStatus: 200 },
    { path: '/api/reviewer/bids?conference_id=00000000-0000-4000-8000-000000000000', as: 'reviewer', expectStatus: 403 },
    { path: '/api/reviewer/bids?conference_id={{conf}}', as: 'reviewer', expectStatus: 200, expectJson: { bidding_open: true, total_count: 1, bid_count: 0, 'submissions.0.title': 'Review portal paper' } },
    { method: 'PUT', path: '/api/reviewer/bids/{{submission}}', as: 'reviewer', body: { preference: 'want' }, expectStatus: 200 },
    { path: '/api/reviewer/bids?conference_id={{conf}}', as: 'reviewer', expectJson: { bid_count: 1, 'submissions.0.bid': 'want' } },
    { path: conf + '/members?q=Review%20Portal%20Reviewer', as: 'convenor', expectStatus: 200, save: { reviewer: 'members.0.user_id' } },
    { method: 'POST', path: conf + '/auto-assign/preview', as: 'convenor', body: { reviewers_per_paper: 1, max_papers_per_reviewer: 10, only_unassigned: true }, expectStatus: 200, expectJson: { papers_considered: 1, 'assignments.length': 1, 'assignments.0.reason': 'Bid: wants to review' } },
    { method: 'POST', path: conf + '/auto-assign/confirm', as: 'convenor', body: { due_at: future, assignments: [{ submission_id: '{{submission}}', reviewer_id: '{{reviewer}}' }] }, expectStatus: 201, expectJson: { count: 1 } },
    { path: conf + '/reviewers-pending', as: 'convenor', expectStatus: 200, expectJson: { 'reviewers.length': 1, 'reviewers.0.pending_count': 1 } },
    { method: 'POST', path: conf + '/reviewers/{{reviewer}}/remind', as: 'convenor', expectStatus: 200, expectJson: { sent: 1 } },
    { method: 'POST', path: conf + '/remind-all', as: 'convenor', expectStatus: 200, expectJson: { reviewers_notified: 1 } },
    { path: '/api/reviewer/assignments?conference_id={{conf}}', as: 'reviewer', expectStatus: 200, expectJson: { 'assignments.length': 1, 'assignments.0.status': 'assigned' }, save: { assignment: 'assignments.0.id' } },
    { path: '/api/reviewer/assignments/{{assignment}}', as: 'reviewer', expectStatus: 200 },
    { path: '/api/reviewer/assignments/{{assignment}}', as: 'author', expectStatus: 404 },
    { method: 'POST', path: '/api/reviewer/assignments/{{assignment}}/accept', as: 'reviewer', expectStatus: 200 },
    { method: 'PUT', path: '/api/reviewer/assignments/{{assignment}}/review', as: 'reviewer', body: { originality: 4, comments_to_author: 'Draft comment.' }, expectStatus: 200 },
    { method: 'POST', path: '/api/reviewer/assignments/{{assignment}}/review/submit', as: 'reviewer', body: {
      originality: 4, quality: 4, relevance: 5, methodology: 3, overall_score: 4, confidence: 4,
      recommendation: 'minor_revision', comments_to_author: 'Synthetic review comments.', confidential_comments: 'Synthetic confidential note.',
    }, expectStatus: 200 },
    { method: 'POST', path: conf + '/submissions/{{submission}}/decisions', as: 'reviewer', body: {
      stage: 'abstract', decision: 'accepted',
    }, expectStatus: 403 },
    { method: 'POST', path: conf + '/submissions/{{submission}}/decisions', as: 'convenor', body: {
      stage: 'abstract', decision: 'accepted', comments_to_author: 'Synthetic decision.', internal_notes: 'Contract fixture only.',
    }, expectStatus: 201 },
    { path: conf + '/submissions/{{submission}}', as: 'convenor', generatedIds: 'status_history', expectStatus: 200, expectJson: { 'submission.status': 'accepted', 'assignments.0.status': 'completed', 'decisions.length': 1 } },
    { method: 'POST', path: '/api/reviewer/assignments/{{assignment}}/decline', as: 'reviewer', body: { reason: 'Too late.' }, expectStatus: 409 },
    { method: 'POST', path: '/api/reviewer/assignments/{{assignment}}/conflict', as: 'reviewer', body: { reason: 'Late conflict.' }, expectStatus: 409 },
    { method: 'POST', path: conf + '/remind-all', as: 'convenor', expectStatus: 200, expectJson: { reviewers_notified: 0 } },
  ],
}]
