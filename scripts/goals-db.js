const GOAL_CATEGORIES = [
  { id: 'strength',   label: 'Strength',      icon: '💪', color: '#bcff00' },
  { id: 'cardio',     label: 'Cardio',         icon: '🏃', color: '#00d4ff' },
  { id: 'weight',     label: 'Weight',         icon: '⚖️',  color: '#ff9900' },
  { id: 'habit',      label: 'Habit',          icon: '📅', color: '#cc88ff' },
  { id: 'nutrition',  label: 'Nutrition',      icon: '🥗', color: '#00ff88' },
  { id: 'flexibility',label: 'Flexibility',    icon: '🧘', color: '#ff6688' },
];

const GOAL_TEMPLATES = [
  { title: 'Bench 100kg', category: 'strength', unit: 'kg', target: 100, icon: '🏋️' },
  { title: 'Run 5km', category: 'cardio', unit: 'km', target: 5, icon: '🏃' },
  { title: 'Lose 5kg', category: 'weight', unit: 'kg', target: 5, icon: '⚖️' },
  { title: 'Train 4x per week', category: 'habit', unit: 'sessions', target: 4, icon: '📅' },
  { title: 'Squat 140kg', category: 'strength', unit: 'kg', target: 140, icon: '🏋️' },
  { title: 'Run 10km', category: 'cardio', unit: 'km', target: 10, icon: '🏃' },
  { title: 'Drink 3L water daily', category: 'nutrition', unit: 'litres', target: 3, icon: '💧' },
  { title: 'Touch toes', category: 'flexibility', unit: 'cm', target: 0, icon: '🧘' },
];