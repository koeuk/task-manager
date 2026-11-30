import { Task } from '../models/project.model';

/** Display labels for task status — chips, filter options, CSV and notifications all use these. */
export const TASK_STATUS_LABELS: Record<Task['status'], string> = {
  todo: 'To Do',
  in_progress: 'In Progress',
  review: 'Review',
  completed: 'Completed'
};

/** Display labels for task priority. */
export const TASK_PRIORITY_LABELS: Record<Task['priority'], string> = {
  low: 'Low',
  medium: 'Medium',
  high: 'High',
  critical: 'Critical'
};
