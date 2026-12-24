import { Component, OnInit, signal, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RouterModule, ActivatedRoute } from '@angular/router';
import { WorkingScheduleService, WorkingSchedule, BlockedSlot, CapacitySettings } from '../../../core/services/working-schedule.service';
import { NuvexNotificationService } from '../../../core/services/nuvex-notification.service';

@Component({
  selector: 'app-admin-schedules',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterModule],
  templateUrl: './admin-schedules.component.html',
  styleUrls: ['./admin-schedules.component.css']
})
export class AdminSchedulesComponent implements OnInit {
  private scheduleService = inject(WorkingScheduleService);
  private nuvexNotify = inject(NuvexNotificationService);
  private route = inject(ActivatedRoute);

  readonly schedulesTab = signal<'weekly' | 'blocks'>('weekly');
  readonly weeklySchedules = signal<WorkingSchedule[]>([]);
  readonly blockedSlots = signal<BlockedSlot[]>([]);
  readonly isSavingSchedules = signal<boolean>(false);
  readonly isSavingCapacity = signal<boolean>(false);
  readonly showBlockModal = signal<boolean>(false);
  readonly editingBlockId = signal<number | null>(null);

  capacityForm: CapacitySettings = {
    max_concurrent_slots: 3,
    max_daily_capacity: 12,
    require_deposit: false
  };

  blockForm = {
    title: '',
    blocked_date: '',
    start_time: '13:00',
    end_time: '14:00',
    is_recurring: true,
    reason: 'Pausa para almuerzo'
  };

  ngOnInit(): void {
    // Check if the current route is 'bloqueos'
    this.route.url.subscribe(segments => {
      const path = segments.map(s => s.path).join('/');
      if (path.includes('bloqueo')) {
        this.schedulesTab.set('blocks');
      } else {
        this.schedulesTab.set('weekly');
      }
    });

    this.loadWeeklySchedules();
    this.loadBlockedSlots();
    this.loadCapacitySettings();
  }

  loadCapacitySettings(): void {
    this.scheduleService.getCapacitySettings().subscribe({
      next: (res) => {
        if (res) {
          this.capacityForm = {
            max_concurrent_slots: res.max_concurrent_slots ?? 3,
            max_daily_capacity: res.max_daily_capacity ?? null,
            require_deposit: !!res.require_deposit
          };
        }
      },
      error: (err) => console.error('Error al cargar capacidad operativa:', err)
    });
  }

  saveCapacitySettings(): void {
    const maxSlots = Math.max(1, Number(this.capacityForm.max_concurrent_slots) || 1);
    const rawDaily = this.capacityForm.max_daily_capacity;
    const maxDaily = rawDaily !== null && rawDaily !== undefined && String(rawDaily).trim() !== ''
      ? Math.max(1, Number(rawDaily))
      : null;

    this.isSavingCapacity.set(true);
    this.scheduleService.updateCapacitySettings({
      max_concurrent_slots: maxSlots,
      max_daily_capacity: maxDaily,
      require_deposit: !!this.capacityForm.require_deposit
    }).subscribe({
      next: (res) => {
        this.isSavingCapacity.set(false);
        this.capacityForm = {
          max_concurrent_slots: res.max_concurrent_slots,
          max_daily_capacity: res.max_daily_capacity,
          require_deposit: !!res.require_deposit
        };
        this.nuvexNotify.success('Capacidad actualizada', 'Los cupos simultáneos, el tope diario y la regla de abono se guardaron.');
      },
      error: (err) => {
        this.isSavingCapacity.set(false);
        this.nuvexNotify.error('Error al guardar capacidad', err?.error?.message || 'No fue posible actualizar la capacidad operativa.');
      }
    });
  }

  loadWeeklySchedules(): void {
    this.scheduleService.getSchedules().subscribe({
      next: (res) => this.weeklySchedules.set(res),
      error: (err) => console.error('Error al cargar jornadas:', err)
    });
  }

  saveWeeklySchedules(): void {
    this.isSavingSchedules.set(true);
    this.scheduleService.batchUpdateSchedules(this.weeklySchedules()).subscribe({
      next: () => {
        this.isSavingSchedules.set(false);
        this.nuvexNotify.success('Horarios actualizados', 'La jornada semanal se guardó exitosamente.');
      },
      error: (err) => {
        this.isSavingSchedules.set(false);
        this.nuvexNotify.error('Error al actualizar', err?.error?.message || 'Error al guardar horarios.');
      }
    });
  }

  loadBlockedSlots(): void {
    this.scheduleService.getBlockedSlots().subscribe({
      next: (res) => this.blockedSlots.set(res),
      error: (err) => console.error('Error al cargar bloqueos:', err)
    });
  }

  openCreateBlockModal(dateStr?: string): void {
    this.editingBlockId.set(null);
    this.blockForm = {
      title: '',
      blocked_date: dateStr || new Date().toISOString().split('T')[0],
      start_time: '13:00',
      end_time: '14:00',
      is_recurring: false,
      reason: ''
    };
    this.showBlockModal.set(true);
  }

  openEditBlockModal(slot: BlockedSlot): void {
    this.editingBlockId.set(slot.id);
    this.blockForm = {
      title: slot.title || '',
      blocked_date: slot.blocked_date || new Date().toISOString().split('T')[0],
      start_time: slot.start_time?.substring(0, 5) || '13:00',
      end_time: slot.end_time?.substring(0, 5) || '14:00',
      is_recurring: !!slot.is_recurring,
      reason: slot.reason || ''
    };
    this.showBlockModal.set(true);
  }

  saveBlockedSlot(): void {
    if (!this.blockForm.title.trim()) return;

    const payload: Partial<BlockedSlot> = {
      title: this.blockForm.title.trim(),
      blocked_date: this.blockForm.is_recurring ? null : this.blockForm.blocked_date,
      start_time: this.blockForm.start_time,
      end_time: this.blockForm.end_time,
      is_recurring: this.blockForm.is_recurring,
      reason: this.blockForm.reason?.trim() || null
    };

    const editId = this.editingBlockId();
    if (editId) {
      this.scheduleService.updateBlockedSlot(editId, payload).subscribe({
        next: () => {
          this.showBlockModal.set(false);
          this.editingBlockId.set(null);
          this.nuvexNotify.success('Bloqueo actualizado', 'El bloqueo de horario ha sido modificado exitosamente.');
          this.loadBlockedSlots();
        },
        error: (err) => {
          this.nuvexNotify.error('Error al actualizar', err?.error?.message || 'No fue posible actualizar el bloqueo.');
        }
      });
    } else {
      this.scheduleService.createBlockedSlot(payload).subscribe({
        next: () => {
          this.showBlockModal.set(false);
          this.nuvexNotify.success('Horario bloqueado', 'La franja seleccionada ha quedado reservada.');
          this.loadBlockedSlots();
        },
        error: (err) => {
          this.nuvexNotify.error('Error al bloquear', err?.error?.message || 'No fue posible guardar el bloqueo de horario.');
        }
      });
    }
  }

  async deleteBlockedSlot(id: number): Promise<void> {
    const ok = await this.nuvexNotify.confirm({
      title: '¿Liberar esta franja de horario?',
      subtitle: 'El bloqueo será eliminado y el horario quedará habilitado para citas',
      variant: 'warning',
      icon: 'clock',
      confirmText: 'Sí, liberar',
      cancelText: 'Cancelar'
    });
    if (!ok) return;

    this.scheduleService.deleteBlockedSlot(id).subscribe({
      next: () => {
        this.nuvexNotify.success('Bloqueo eliminado', 'El horario ha sido liberado en el calendario.');
        this.loadBlockedSlots();
      },
      error: (err) => {
        this.nuvexNotify.error('Error al eliminar bloqueo', err?.error?.message || 'No se pudo retirar el bloqueo.');
      }
    });
  }

  async deleteBlockedSlotFromModal(): Promise<void> {
    const id = this.editingBlockId();
    if (!id) return;
    this.showBlockModal.set(false);
    await this.deleteBlockedSlot(id);
  }
}
