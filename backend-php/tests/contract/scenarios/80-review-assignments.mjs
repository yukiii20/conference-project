const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const title = 'Review assignment contract paper'
const authorEmail = 'review-author-$RUN@example.test'
const reviewerEmail = 'reviewer-$RUN@example.test'
const now = Date.now()

export default [{
  name: 'review overview, eligibility and reviewer assignment',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: conf + '/submissions', as: 'unauthenticated', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, expectStatus: 200 },
    { path: conf + '/submissions', as: 'convenor', expectStatus: 200 },
    { path: conf + '/submissions?track_id=bad', as: 'convenor', expectStatus: 400 },
    { path: conf + '/reviewers', as: 'convenor', expectStatus: 400 },
    { path: conf + '/submissions/00000000-0000-4000-8000-000000000000', as: 'convenor', expectStatus: 404 },
    { method: 'POST', path: conf + '/tracks', as: 'convenor', body: { name: 'Review assignment track' }, expectStatus: 201, save: { track: 'id' } },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Review Contract Author', email: authorEmail, password, phone: '9877777777', requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { path: conf + '/role-requests?status=pending', as: 'convenor', expectStatus: 200, save: { authorRequest: 'requests.0.id' } },
    { method: 'POST', path: '/api/role-requests/{{authorRequest}}/approve', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Review Contract Reviewer', email: reviewerEmail, password, phone: '9877777778', requested_role: 'reviewer', conference_id: '{{conf}}' }, expectStatus: 201 },
    { path: conf + '/role-requests?status=pending', as: 'convenor', expectStatus: 200, save: { reviewerRequest: 'requests.0.id' } },
    { method: 'POST', path: '/api/role-requests/{{reviewerRequest}}/approve', as: 'convenor', expectStatus: 200 },
    { method: 'PUT', path: conf + '/deadlines', as: 'convenor', body: { deadlines: [{ deadline_type: 'abstract_submission', opens_at: new Date(now - 3600000).toISOString(), closes_at: new Date(now + 3600000).toISOString() }] }, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: authorEmail, password, role: 'author', conference }, expectStatus: 200 },
    { method: 'POST', path: conf + '/submissions', as: 'author', body: { track_id: '{{track}}', title, abstract: 'A synthetic paper for review contract verification.' }, expectStatus: 201, save: { submission: 'id' } },
    { method: 'POST', path: '/api/submissions/{{submission}}/submit', as: 'author', generatedIds: 'status_history', expectStatus: 200 },
    { path: conf + '/submissions?status=submitted&q=Review', as: 'convenor', expectStatus: 200, expectJson: { 'submissions.0.title': title, 'submissions.0.assignment_count': 0, 'submissions.0.completed_count': 0, 'submissions.0.avg_score': null } },
    { path: conf + '/submissions/{{submission}}', as: 'convenor', generatedIds: 'status_history', expectStatus: 200, expectJson: { 'submission.title': title, 'authors.length': 1, 'assignments.length': 0, 'decisions.length': 0 } },
    { path: conf + '/reviewers?submission_id={{submission}}', as: 'convenor', expectStatus: 200, expectJson: { 'reviewers.length': 1, 'reviewers.0.is_author_of_submission': false, 'reviewers.0.already_assigned': false, 'reviewers.0.has_conflict': false } },
    { method: 'POST', path: conf + '/submissions/{{submission}}/assignments', as: 'convenor', body: { reviewer_id: '00000000-0000-4000-8000-000000000000', due_at: new Date(now + 86400000).toISOString() }, expectStatus: 400 },
    { path: conf + '/members?q=Review%20Contract%20Reviewer', as: 'convenor', expectStatus: 200, save: { reviewerUser: 'members.0.user_id' } },
    { method: 'POST', path: conf + '/submissions/{{submission}}/assignments', as: 'convenor', body: { reviewer_id: '{{reviewerUser}}', due_at: new Date(now + 86400000).toISOString() }, expectStatus: 201, save: { assignment: 'id' } },
    { method: 'POST', path: conf + '/submissions/{{submission}}/assignments', as: 'convenor', body: { reviewer_id: '{{reviewerUser}}', due_at: new Date(now + 86400000).toISOString() }, concurrentStatuses: [409, 409] },
    { path: conf + '/submissions?status=under_review', as: 'convenor', expectJson: { 'submissions.0.assignment_count': 1 } },
    { path: conf + '/submissions/{{submission}}', as: 'convenor', generatedIds: 'status_history', expectJson: { 'assignments.length': 1, 'assignments.0.status': 'assigned' } },
    { method: 'POST', path: conf + '/submissions/{{submission}}/assignments', as: 'convenor', body: { reviewer_id: '{{reviewerUser}}', due_at: new Date(now + 86400000).toISOString() }, expectStatus: 409 },
    { method: 'POST', path: conf + '/conflicts', as: 'convenor', body: { submission_id: '{{submission}}', user_id: '{{reviewerUser}}', reason: 'Synthetic conflict' }, expectStatus: 201, save: { conflict: 'id' } },
    { path: conf + '/reviewers?submission_id={{submission}}', as: 'convenor', expectJson: { 'reviewers.0.has_conflict': true } },
    { method: 'DELETE', path: conf + '/assignments/{{assignment}}', body: { reason: 'Synthetic cancellation' }, expectStatus: 401 },
    { method: 'DELETE', path: conf + '/assignments/{{assignment}}', as: 'convenor', body: { reason: '' }, expectStatus: 400 },
    { method: 'DELETE', path: conf + '/assignments/00000000-0000-4000-8000-000000000000', as: 'convenor', body: { reason: 'Synthetic cancellation' }, expectStatus: 404 },
    { method: 'DELETE', path: conf + '/assignments/{{assignment}}', as: 'convenor', body: { reason: 'Reviewer unavailable, synthetic cancellation' }, expectStatus: 200, expectJson: { message: 'Assignment cancelled.' } },
    { path: conf + '/submissions/{{submission}}', as: 'convenor', generatedIds: 'status_history', expectJson: { 'assignments.length': 1, 'assignments.0.status': 'cancelled' } },
  ],
}]
