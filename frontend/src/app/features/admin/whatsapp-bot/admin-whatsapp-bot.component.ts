import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import {
  WhatsAppBotAdminService,
  WhatsAppBotSettings,
  WhatsAppBotStats,
  BotKeywordRule,
  BotConversationItem,
  BotMessageItem,
} from '../../../core/services/whatsapp-bot-admin.service';
import { NuvexNotificationService } from '../../../core/services/nuvex-notification.service';

interface SimChatBubble {
  sender: 'client' | 'bot';
  text: string;
  header?: string | null;
  footer?: string | null;
  type?: 'text' | 'buttons' | 'list';
  buttons?: Array<{ id: string; title: string }>;
  sections?: Array<{ title: string; rows: Array<{ id: string; title: string; description?: string }> }>;
  triggerHandoff?: boolean;
}

@Component({
  selector: 'app-admin-whatsapp-bot',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './admin-whatsapp-bot.component.html',
})
export class AdminWhatsAppBotComponent implements OnInit {
  private botService = inject(WhatsAppBotAdminService);
  private notifier = inject(NuvexNotificationService);

  readonly activeTab = signal<'config' | 'conversations'>('config');
  readonly loadingSettings = signal<boolean>(true);
  readonly savingSettings = signal<boolean>(false);
  readonly webhookUrl = signal<string>('');

  readonly stats = signal<WhatsAppBotStats>({
    total_conversations: 0,
    human_handoff_count: 0,
    bot_replies_today: 0,
    total_bot_replies: 0,
  });

  // Formulario de configuración
  settings: WhatsAppBotSettings = {
    is_enabled: false,
    only_trigger_on_keywords: true,
    trigger_keywords: 'agenda, agendar, cita, lavado, casco, nitido, precio, precios, servicio, servicios',
    welcome_message: '',
    schedule_info_message: '',
    handoff_message: '',
    fallback_message: '',
    handoff_pause_minutes: 720,
    cooldown_seconds: 12,
    keyword_rules: [],
  };

  // Simulador interactivo
  readonly simInput = signal<string>('');
  readonly simLoading = signal<boolean>(false);
  readonly simMessages = signal<SimChatBubble[]>([]);
  readonly simStep = signal<string | null>(null);
  readonly simContext = signal<Record<string, any>>({});

  // Conversaciones (Tabla)
  readonly loadingConversations = signal<boolean>(false);
  readonly conversations = signal<BotConversationItem[]>([]);
  readonly convPage = signal<number>(1);
  readonly convLastPage = signal<number>(1);
  readonly convTotal = signal<number>(0);
  readonly convFilterStatus = signal<'all' | 'bot_active' | 'human_handoff'>('all');
  readonly convSearch = signal<string>('');
  readonly busyConvId = signal<number | null>(null);

  // Modal de historial de conversación
  readonly selectedConversation = signal<BotConversationItem | null>(null);
  readonly conversationMessages = signal<BotMessageItem[]>([]);
  readonly loadingDetail = signal<boolean>(false);

  ngOnInit(): void {
    this.loadSettings();
  }

  switchTab(tab: 'config' | 'conversations'): void {
    this.activeTab.set(tab);
    if (tab === 'conversations' && this.conversations().length === 0) {
      this.loadConversations(1);
    }
  }

  loadSettings(): void {
    this.loadingSettings.set(true);
    this.botService.getSettings().subscribe({
      next: (res) => {
        this.loadingSettings.set(false);
        if (res?.success && res.data) {
          this.settings = {
            ...res.data.settings,
            keyword_rules: (res.data.settings.keyword_rules || []).map(r => ({ ...r })),
          };
          this.stats.set(res.data.stats);
          this.webhookUrl.set(res.data.webhook_url || '');
        }
      },
      error: () => {
        this.loadingSettings.set(false);
        this.notifier.error('No se pudo cargar la configuración del bot.');
      }
    });
  }

  saveSettings(): void {
    if (this.savingSettings()) return;
    this.savingSettings.set(true);

    this.botService.updateSettings(this.settings).subscribe({
      next: (res) => {
        this.savingSettings.set(false);
        this.notifier.success(res?.message || 'Configuración guardada.');
      },
      error: (err) => {
        this.savingSettings.set(false);
        this.notifier.error(err?.error?.message || 'No se pudo guardar la configuración del bot.');
      }
    });
  }

  addKeywordRule(): void {
    const nextRule: BotKeywordRule = {
      id: `rule_${Date.now()}`,
      keywords: '',
      response: '',
      is_active: true,
    };
    this.settings.keyword_rules = [...this.settings.keyword_rules, nextRule];
  }

  removeKeywordRule(index: number): void {
    this.settings.keyword_rules = this.settings.keyword_rules.filter((_, i) => i !== index);
  }

  // ---- Simulador ----
  sendSimulation(customText?: string, interactiveId?: string): void {
    const text = (customText ?? this.simInput()).trim();
    if (!text && !interactiveId) return;
    if (this.simLoading()) return;

    this.simMessages.update(list => [...list, {
      sender: 'client',
      text: text || interactiveId || '',
    }]);

    if (!customText) {
      this.simInput.set('');
    }

    this.simLoading.set(true);
    this.botService.simulate(text, interactiveId, this.simStep(), this.simContext()).subscribe({
      next: (res) => {
        this.simLoading.set(false);
        if (res?.success && res.data) {
          this.simStep.set(res.data.step || null);
          this.simContext.set(res.data.context || {});
          this.simMessages.update(list => [...list, {
            sender: 'bot',
            text: res.data.body,
            header: res.data.header,
            footer: res.data.footer,
            type: res.data.type,
            buttons: res.data.buttons || [],
            sections: res.data.sections || [],
            triggerHandoff: res.data.trigger_handoff,
          }]);
        }
      },
      error: () => {
        this.simLoading.set(false);
        this.notifier.error('No se pudo ejecutar la simulación.');
      }
    });
  }

  resetSimulation(): void {
    this.simMessages.set([]);
    this.simStep.set(null);
    this.simContext.set({});
  }

  // ---- Conversaciones ----
  loadConversations(page: number = 1): void {
    this.loadingConversations.set(true);
    this.convPage.set(page);

    this.botService.getConversations({
      status: this.convFilterStatus(),
      search: this.convSearch(),
      page,
      per_page: 12,
    }).subscribe({
      next: (res) => {
        this.loadingConversations.set(false);
        this.conversations.set(res?.data || []);
        this.convPage.set(res?.meta?.current_page ?? 1);
        this.convLastPage.set(res?.meta?.last_page ?? 1);
        this.convTotal.set(res?.meta?.total ?? 0);
      },
      error: () => {
        this.loadingConversations.set(false);
        this.notifier.error('No se pudieron cargar las conversaciones.');
      }
    });
  }

  openConversationDetail(conv: BotConversationItem): void {
    this.selectedConversation.set(conv);
    this.conversationMessages.set([]);
    this.loadingDetail.set(true);

    this.botService.getConversationDetail(conv.id).subscribe({
      next: (res) => {
        this.loadingDetail.set(false);
        if (res?.success && res.data) {
          this.selectedConversation.set(res.data.conversation);
          this.conversationMessages.set(res.data.messages || []);
        }
      },
      error: () => {
        this.loadingDetail.set(false);
        this.notifier.error('No se pudo cargar el historial del chat.');
      }
    });
  }

  closeConversationDetail(): void {
    this.selectedConversation.set(null);
    this.conversationMessages.set([]);
  }

  togglePause(conv: BotConversationItem): void {
    if (this.busyConvId() === conv.id) return;
    this.busyConvId.set(conv.id);

    this.botService.togglePause(conv.id).subscribe({
      next: (res) => {
        this.busyConvId.set(null);
        if (res?.success && res.data) {
          this.conversations.update(list => list.map(item => item.id === conv.id ? res.data : item));
          if (this.selectedConversation()?.id === conv.id) {
            this.selectedConversation.set(res.data);
          }
          this.notifier.success(res.message);
          this.loadSettings();
        }
      },
      error: () => {
        this.busyConvId.set(null);
        this.notifier.error('No se pudo cambiar el estado del bot para esta conversación.');
      }
    });
  }
}
